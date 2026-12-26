<?php

namespace Modules\DeviceSubscriptions\Http\Controllers\Sync;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Modules\Core\Http\Responses\ApiResponse;
use Modules\DeviceSubscriptions\Application\DTO\EnrolledSeat;
use Modules\DeviceSubscriptions\Application\Services\SyncEnrollmentService;
use Modules\DeviceSubscriptions\Application\Services\SyncRecoveryService;
use Modules\DeviceSubscriptions\Application\Support\RecoveryAttemptLimiter;
use Modules\DeviceSubscriptions\Domain\Contracts\SyncContext;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSeat;
use Modules\DeviceSubscriptions\Infrastructure\Auth\SyncRequestToken;

/**
 * Enrollment and seat management for multi-device sync (ADR 0011, Decisions 3, 5, 13).
 *
 * `enroll` is public — a joining device has no seat yet and presents its join
 * token in the body. Everything else runs behind `auth:device-sync`, and the
 * owner-only actions (minting tokens, attaching a bootstrap, revoking a device)
 * additionally require the owner seat. Every {joinToken}/{seat} is re-scoped to
 * the caller's business, so a valid id from another business 404s.
 */
final class SyncEnrollmentController extends SyncController
{
    public function __construct(
        SyncContext $context,
        private readonly SyncEnrollmentService $enrollment,
        private readonly SyncRecoveryService $recovery,
        private readonly RecoveryAttemptLimiter $recoveryAttempts,
    ) {
        parent::__construct($context);
    }

    /**
     * POST /api/v1/sync/business — owner onboarding (public, licensing identity).
     *
     * Stands up the caller device's sync business and returns its owner seat token.
     * This is the entry point for the whole feature: it is what a licensed single
     * device calls to enable multi-device, before any join token or seat exists.
     * Authenticated by the device's licensing identity, not a sync seat (it has none
     * yet).
     *
     * A device that already is the main phone of a shop must prove it (ADR 0011, 5c):
     * with its current sync token as Bearer, or with a `recovery_code` from support.
     * If a code is sent, only the code decides, and the 201 says `recovered: true`.
     */
    public function establish(Request $request): JsonResponse
    {
        $request->validate([
            'app_name' => ['required', 'string', 'max:50'],
            'device_id' => ['required', 'string', 'max:200'],
            'push_token' => ['nullable', 'string', 'max:255'],
            'fcm_token' => ['nullable', 'string', 'max:255'],
            'name' => ['sometimes', 'nullable', 'string', 'max:191'],
            'recovery_code' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->guardSync(function () use ($request): JsonResponse {
            $appName = (string) $request->string('app_name');
            $deviceId = (string) $request->string('device_id');
            $pushToken = $this->pushTokenFrom($request);
            $name = $request->filled('name') ? (string) $request->string('name') : null;

            $withCode = $request->filled('recovery_code');

            $enrolled = $withCode
                ? $this->recoveryAttempts->guard(
                    $deviceId,
                    (string) $request->ip(),
                    fn (): EnrolledSeat => $this->recovery->recover(
                        $appName,
                        $deviceId,
                        (string) $request->string('recovery_code'),
                        $pushToken,
                        $name,
                    ),
                )
                : $this->enrollment->onboardOwner($appName, $deviceId, $pushToken, $name, SyncRequestToken::from($request));

            $enrolled->seat->loadMissing('business');

            return ApiResponse::success([
                'sync_token' => $enrolled->plaintext,
                'seat' => [
                    'uuid' => $enrolled->seat->uuid,
                    'role' => $enrolled->seat->role,
                    'device_id' => $enrolled->seat->device_id,
                    'name' => $enrolled->seat->name,
                ],
                'business_uuid' => $enrolled->seat->business->uuid,
                'device_allowance' => $enrolled->seat->business->device_allowance,
                // A server without recovery codes ignores the code and opens an empty
                // shop, also with 201. There this field is missing, so the app can tell.
                'recovered' => $withCode,
                'bootstrap' => [
                    'cursor' => $enrolled->bootstrap->cursor,
                    'snapshot_url' => $enrolled->bootstrap->snapshotUrl,
                    'snapshot_sha256' => $enrolled->bootstrap->snapshotSha256,
                ],
            ], status: 201);
        });
    }

    /** POST /api/v1/sync/join-tokens — owner mints a single-use enrollment QR. */
    public function mintJoinToken(): JsonResponse
    {
        $this->requireOwner();

        return $this->guardSync(function (): JsonResponse {
            $business = $this->business();
            $minted = $this->enrollment->mintJoinToken($business);

            return ApiResponse::success([
                'join_token' => $minted->plaintext,
                'expires_at' => $minted->token->expires_at->toIso8601String(),
                'business_uuid' => $business->uuid,
            ], status: 201);
        });
    }

    /**
     * POST /api/v1/sync/join-tokens/{joinToken}/bootstrap — owner uploads the
     * bootstrap snapshot and its cursor `C` (Decision 13). The cursor is the
     * owner's OWN local pull cursor; the SHA-256 is owner-computed and stored as-is
     * so the joiner's integrity check is end-to-end owner→joiner (H2).
     *
     * `{joinToken}` is the RAW join-token string the mint returned — the same value
     * the joiner later sends to POST /sync/enroll — looked up by hash, never a record
     * uuid (the uuid is never handed out). A token that is unknown or belongs to
     * another business resolves to nothing and 404s, the feature's isolation rule.
     */
    public function attachBootstrap(Request $request, string $joinToken): JsonResponse
    {
        $this->requireOwner();

        $token = $this->enrollment->resolveOwnedJoinToken($joinToken, $this->business());

        abort_if($token === null, 404);

        $maxKb = Config::integer('device-subscriptions.sync.snapshot_max_kb');

        $request->validate([
            'cursor' => ['required', 'integer', 'min:0'],
            'snapshot_sha256' => ['required', 'string', 'size:64'],
            'snapshot' => ['required', 'file', 'max:'.$maxKb],
        ]);

        $file = $request->file('snapshot');

        if (! $file instanceof UploadedFile) {
            abort(422);
        }

        $path = $file->store('snapshots', Config::string('device-subscriptions.sync.snapshot_disk'));

        if ($path === false) {
            abort(500);
        }

        $cursor = $request->integer('cursor');
        $this->enrollment->attachBootstrap($token, $cursor, $path, (string) $request->string('snapshot_sha256'));

        return ApiResponse::success([
            'join_token_uuid' => $token->uuid,
            'cursor' => $cursor,
        ]);
    }

    /** POST /api/v1/sync/enroll — a joining device redeems a join token (public). */
    public function enroll(Request $request): JsonResponse
    {
        $request->validate([
            'join_token' => ['required', 'string'],
            'device_id' => ['required', 'string', 'max:200'],
            'push_token' => ['nullable', 'string', 'max:255'],
            'fcm_token' => ['nullable', 'string', 'max:255'],
            'name' => ['sometimes', 'nullable', 'string', 'max:191'],
        ]);

        return $this->guardSync(function () use ($request): JsonResponse {
            $enrolled = $this->enrollment->enroll(
                (string) $request->string('join_token'),
                (string) $request->string('device_id'),
                $this->pushTokenFrom($request),
                $request->filled('name') ? (string) $request->string('name') : null,
            );

            $enrolled->seat->loadMissing('business');

            return ApiResponse::success([
                'sync_token' => $enrolled->plaintext,
                'seat' => [
                    'uuid' => $enrolled->seat->uuid,
                    'role' => $enrolled->seat->role,
                    'device_id' => $enrolled->seat->device_id,
                    'name' => $enrolled->seat->name,
                ],
                'business_uuid' => $enrolled->seat->business->uuid,
                'bootstrap' => [
                    'cursor' => $enrolled->bootstrap->cursor,
                    'snapshot_url' => $enrolled->bootstrap->snapshotUrl,
                    'snapshot_sha256' => $enrolled->bootstrap->snapshotSha256,
                ],
            ], status: 201);
        });
    }

    /**
     * GET /api/v1/sync/devices — the business's seats (any authenticated device).
     *
     * `data` is the seat list; the allowance summary sits in `meta` so a client can
     * render "N of M phones used" from the SERVER's numbers, not a value cached at
     * enrollment. `seats_used` is the active (non-revoked) seat count — the same
     * figure the allowance check enforces against — so the two numbers always agree.
     *
     * `device_id` is filled only on the caller's own row and null on the others, which
     * are identified by `uuid`: a phone needs no other phone's id (ADR 0011, 5c).
     */
    public function devices(): JsonResponse
    {
        $business = $this->business();
        $seats = $this->enrollment->seatsFor($business);
        $ownSeatId = $this->seatId();

        return ApiResponse::success(
            $seats->map(fn (DeviceSeat $seat): array => [
                'uuid' => $seat->uuid,
                'device_id' => $seat->id === $ownSeatId ? $seat->device_id : null,
                'role' => $seat->role,
                'name' => $seat->name,
                'revoked' => ! $seat->isActive(),
                'last_used_at' => $seat->last_used_at?->toIso8601String(),
                'created_at' => $seat->created_at?->toIso8601String(),
            ])->all(),
            meta: [
                'device_allowance' => $business->device_allowance,
                'seats_used' => $business->activeSeatCount(),
            ],
        );
    }

    /**
     * PATCH /api/v1/sync/devices/me — the calling phone stores its own push token.
     *
     * Without it, a token could be saved only together with a change, so a phone
     * that only reads was never rung (ADR 0011, 9a). Open to every seat, unlike
     * PATCH devices/{seat}: the target is the seat behind the sync token. It rings
     * nobody, and it answers with JSON (not 204) because the shipped client cannot
     * read an empty success body.
     */
    public function updateOwnDevice(Request $request): JsonResponse
    {
        $request->validate([
            'push_token' => ['required', 'string', 'max:255'],
        ]);

        $seat = $this->enrollment->storePushToken(
            $this->seatId(),
            (string) $request->string('push_token'),
        );

        return ApiResponse::success([
            'uuid' => $seat->uuid,
            'push_token_saved' => true,
        ]);
    }

    /**
     * DELETE /api/v1/sync/devices/{seat} — owner revokes a member seat. The owner
     * seat is refused (R1); revocation is not a remote wipe (R2).
     */
    public function revokeDevice(DeviceSeat $seat): JsonResponse
    {
        $this->requireOwner();
        $this->assertOwnedByBusiness($seat->device_business_id);

        return $this->guardSync(function () use ($seat): JsonResponse {
            $this->enrollment->revokeSeat($seat);

            return ApiResponse::success([
                'uuid' => $seat->uuid,
                'revoked' => true,
            ]);
        });
    }

    /**
     * PATCH /api/v1/sync/devices/{seat} — owner sets a seat's display name so the
     * registry can tell two identical tills apart. Owner-only, same rule as revoke,
     * but here the owner seat IS a valid target (an owner names its own till). The
     * name is normalised server-side; a null or empty value clears it. Cross-business
     * seats 404, never 403 (the feature's isolation invariant).
     */
    public function renameDevice(Request $request, DeviceSeat $seat): JsonResponse
    {
        $this->requireOwner();
        $this->assertOwnedByBusiness($seat->device_business_id);

        $request->validate([
            'name' => ['present', 'nullable', 'string', 'max:191'],
        ]);

        $renamed = $this->enrollment->renameSeat(
            $seat,
            $request->filled('name') ? (string) $request->string('name') : null,
        );

        return ApiResponse::success([
            'uuid' => $renamed->uuid,
            'name' => $renamed->name,
        ]);
    }
}
