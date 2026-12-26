<?php

namespace Modules\DeviceSubscriptions\Application\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Modules\DeviceSubscriptions\Application\DTO\BootstrapHandoff;
use Modules\DeviceSubscriptions\Application\DTO\EnrolledSeat;
use Modules\DeviceSubscriptions\Application\DTO\MintedJoinToken;
use Modules\DeviceSubscriptions\Application\Support\SeatTokenIssuer;
use Modules\DeviceSubscriptions\Application\Support\SyncTokenGenerator;
use Modules\DeviceSubscriptions\Domain\Exceptions\SyncException;
use Modules\DeviceSubscriptions\Domain\Models\DeviceBusiness;
use Modules\DeviceSubscriptions\Domain\Models\DeviceJoinToken;
use Modules\DeviceSubscriptions\Domain\Models\DevicePlan;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSeat;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSubscription;

/**
 * Enrollment and seat life-cycle for multi-device sync (ADR 0011, Decisions 3, 5, 13).
 *
 * Owns three flows: an owner device establishing a business (the anchor seat),
 * an owner minting a single-use join token (with an optional bootstrap snapshot),
 * and a joining device redeeming that token for its own durable sync credential.
 * Every seat is scoped to exactly one business — cross-business isolation is the
 * feature's paramount security property, so identity is always derived from the
 * server-side seat/business, never from a request body.
 *
 * Creating a recovery code and using one live in {@see SyncRecoveryService}.
 */
final class SyncEnrollmentService
{
    public function __construct(
        private readonly SyncTokenGenerator $tokens,
        private readonly SeatTokenIssuer $seatTokens,
    ) {}

    /**
     * Resolve the live seat a sync token authenticates as, or null (the
     * `device-sync` guard resolver). Lookup is by hash — a wrong or revoked token
     * simply misses. Refreshes `last_used_at` on success.
     */
    public function authenticate(string $token): ?DeviceSeat
    {
        $seat = DeviceSeat::query()
            ->where('token_hash', $this->tokens->hash($token))
            ->first();

        if ($seat === null || ! $seat->isActive()) {
            return null;
        }

        $now = Carbon::now();

        $seat->forceFill([
            'last_used_at' => $now,
            // From here on we know that the phone has this token (ADR 0011, 5c).
            'token_first_used_at' => $seat->token_first_used_at ?? $now,
        ])->save();

        return $seat;
    }

    /**
     * True when this token belongs to a removed seat. {@see authenticate()} answers
     * null for such a token and for an unknown one, but the app must be able to tell
     * the two apart (ADR 0011, 5c).
     */
    public function isRevokedToken(string $token): bool
    {
        return DeviceSeat::query()
            ->where('token_hash', $this->tokens->hash($token))
            ->whereNotNull('revoked_at')
            ->exists();
    }

    /**
     * Stand up a new business and its OWNER seat in one step — the entry point
     * for the first device of a shop. The owner seat is role=owner (never
     * revocable, R1) and starts on an empty change log, so its bootstrap is
     * cursor 0 with no snapshot.
     *
     * The `app_name` and `device_allowance` are set server-side; `verified` and
     * `expires_at` mirror the subscription that authorised this business.
     */
    public function establishBusiness(
        string $appName,
        string $deviceId,
        int $deviceAllowance,
        bool $verified = false,
        ?Carbon $expiresAt = null,
        ?string $planId = null,
        ?string $pushToken = null,
        ?string $name = null,
    ): EnrolledSeat {
        if ($deviceId === DeviceSubscription::FALLBACK_DEVICE_ID) {
            throw SyncException::fallbackDeviceRejected();
        }

        return DB::transaction(function () use ($appName, $deviceId, $deviceAllowance, $verified, $expiresAt, $planId, $pushToken, $name): EnrolledSeat {
            $business = DeviceBusiness::query()->create([
                'app_name' => $appName,
                'is_verified' => $verified,
                'expires_at' => $expiresAt,
                'plan_id' => $planId,
                'device_allowance' => $deviceAllowance,
                'last_seq' => 0,
            ]);

            return $this->createMainSeat($business, $deviceId, $pushToken, $name);
        });
    }

    /**
     * Onboard the owner: promote a licensed single device into a sync business and
     * hand back its owner seat token (ADR 0011). This is the head of the whole
     * enrollment chain — until it runs, no owner seat exists to mint join tokens.
     *
     * Authenticated by the device's LICENSING identity (`app_name` + `device_id`),
     * the only identity the device holds before it has a sync seat — the same
     * anchor `check_device` uses. The device must already carry a verified
     * subscription; that subscription's state seeds the business (expiry, plan,
     * verification), and `device_subscriptions.business_id` is linked so
     * `check_device` reads the business thereafter (Decision 1/30).
     *
     * A device that is already the main phone of a shop gets no second shop, and it
     * gets a new token only with a PROOF (5c): `$proofToken`, its current sync token.
     * The device id alone proves nothing, because it is not a secret. A phone that
     * lost its token needs a recovery code ({@see SyncRecoveryService::recover()}).
     */
    public function onboardOwner(
        string $appName,
        string $deviceId,
        ?string $pushToken = null,
        ?string $name = null,
        ?string $proofToken = null,
    ): EnrolledSeat {
        if (DeviceSubscription::isFallbackId($deviceId)) {
            throw SyncException::fallbackDeviceRejected();
        }

        return DB::transaction(function () use ($appName, $deviceId, $pushToken, $name, $proofToken): EnrolledSeat {
            // Locked first: two first links of one phone at the same moment must not
            // make two shops.
            /** @var DeviceSubscription|null $device */
            $device = DeviceSubscription::query()
                ->forDevice($deviceId, $appName)
                ->lockForUpdate()
                ->first();

            $mainSeats = DeviceSeat::query()->mainPhone($deviceId, $appName)->lockForUpdate()->get();

            // Before the licence check: a shop whose licence is gone keeps its data.
            if ($mainSeats->isNotEmpty()) {
                return $this->linkMainPhoneAgain($mainSeats, $proofToken, $pushToken, $name);
            }

            if ($device === null || ! $device->is_verified) {
                throw SyncException::subscriptionRequired();
            }

            // First time: stand up the business from the device's own subscription.
            $business = (new DeviceBusiness)->forceFill([
                'app_name' => $appName,
                'owner_phone' => filled($device->phone) ? $device->phone : null,
                'is_verified' => $device->is_verified,
                'expires_at' => $device->expires_at,
                'trial_expires_at' => $device->trial_expires_at,
                'plan_id' => $device->plan_id,
                'device_allowance' => $this->allowanceFor($appName, $device->plan_id),
                'last_seq' => 0,
            ]);
            $business->save();

            $device->forceFill(['business_id' => $business->id])->save();

            return $this->createMainSeat($business, $deviceId, $pushToken, $name);
        }, attempts: 3);
    }

    /** The first seat of a new shop. Its change log is empty, so the cursor is 0. */
    private function createMainSeat(DeviceBusiness $business, string $deviceId, ?string $pushToken, ?string $name): EnrolledSeat
    {
        $seat = new DeviceSeat([
            'device_business_id' => $business->id,
            'app_name' => $business->app_name,
            'device_id' => $deviceId,
            'node_id' => DeviceSeat::nodeIdFor($deviceId),
            'role' => DeviceSeat::ROLE_OWNER,
            'name' => DeviceSeat::normalizeName($name),
            'push_token' => $pushToken,
        ]);
        $plaintext = $this->seatTokens->put($seat);
        $seat->save();

        return new EnrolledSeat($seat, $plaintext, new BootstrapHandoff(0));
    }

    /**
     * A new token for a phone that is already the main phone of its shop (5c).
     *
     * One phone has one main seat. Test phones from before 5c can have two, and then
     * the token says which shop is meant.
     *
     * @param  Collection<int, DeviceSeat>  $mainSeats
     */
    private function linkMainPhoneAgain(Collection $mainSeats, ?string $proofToken, ?string $pushToken, ?string $name): EnrolledSeat
    {
        foreach ($mainSeats as $seat) {
            $plaintext = $this->newTokenWithProof($seat, $proofToken);

            if ($plaintext === null) {
                continue;
            }

            $seat->forceFill([
                'push_token' => $pushToken ?? $seat->push_token,
                // A phone may propose its model name again, but a name that the owner
                // chose always wins — only fill a blank one.
                'name' => $seat->name ?? DeviceSeat::normalizeName($name),
            ])->save();

            $business = $seat->business()->firstOrFail();

            return new EnrolledSeat($seat, $plaintext, new BootstrapHandoff($business->last_seq));
        }

        throw SyncException::ownerProofRequired();
    }

    /**
     * Fill a new token on the main seat, or return null when the caller did not prove
     * that it is this phone (5c).
     *
     * The proof is the current token. While our last answer may be lost, the request
     * may be repeated: with the token from before the change, or without any token when
     * the lost answer was the first link itself, because then the phone never had one.
     */
    private function newTokenWithProof(DeviceSeat $seat, ?string $proofToken): ?string
    {
        $proof = $proofToken !== null ? $this->tokens->hash($proofToken) : null;

        if ($proof !== null && hash_equals($seat->token_hash, $proof)) {
            return $this->seatTokens->renew($seat);
        }

        if (! $seat->answerMayBeLost()) {
            return null;
        }

        $isFirstLink = $seat->token_changed_at === null;
        $hasTokenFromBefore = $proof !== null
            && $seat->previous_token_hash !== null
            && hash_equals($seat->previous_token_hash, $proof);

        return $isFirstLink || $hasTokenFromBefore ? $this->seatTokens->put($seat) : null;
    }

    /**
     * The seat allowance a business's plan grants (ADR 0011, Decision 3).
     *
     * The plan's own `device_allowance` is the source of truth — set on the plan
     * in the dashboard, so a tier is provisioned like any other plan attribute. Two
     * fallbacks remain, in order, for the cases where a plan row cannot be resolved:
     * the operator `sync.plan_allowance` override map (a legacy knob, kept so a value
     * set before this wiring is never silently dropped), then the single-device
     * `default_allowance`. A trial owner with no plan takes the default until they buy.
     */
    private function allowanceFor(string $appName, ?string $planId): int
    {
        $fromPlan = DevicePlan::allowanceFor($planId, $appName);

        if ($fromPlan !== null) {
            return max(1, $fromPlan);
        }

        $map = Config::array('device-subscriptions.sync.plan_allowance');
        $value = $planId !== null ? ($map[$planId] ?? null) : null;

        return is_int($value) ? $value : Config::integer('device-subscriptions.sync.default_allowance');
    }

    /**
     * Mint a single-use, short-TTL join token for a business (owner action). The
     * plaintext is returned once for the owner to render as a QR; only its hash is
     * stored. A bootstrap snapshot may be attached afterwards via {@see attachBootstrap()}.
     */
    public function mintJoinToken(DeviceBusiness $business): MintedJoinToken
    {
        $generated = $this->tokens->generateJoinToken();

        $ttlMinutes = Config::integer('device-subscriptions.sync.join_token_ttl_minutes');

        $token = DeviceJoinToken::query()->create([
            'device_business_id' => $business->id,
            'token_hash' => $generated->hash,
            'expires_at' => Carbon::now()->addMinutes($ttlMinutes),
        ]);

        return new MintedJoinToken($token, $generated->plaintext);
    }

    /**
     * Resolve a join token from its RAW plaintext, scoped to one business — the
     * lookup behind the bootstrap upload. The plaintext is never stored, so the
     * match is by hash; scoping to the business makes a token minted by another
     * shop invisible (returns null → the controller 404s, the isolation rule). This
     * is the same identifier the joiner presents to {@see enroll()}, so the owner
     * uploads against the exact string the mint handed back — no record uuid is ever
     * exposed for a client to build a URL from.
     */
    public function resolveOwnedJoinToken(string $plaintext, DeviceBusiness $business): ?DeviceJoinToken
    {
        return DeviceJoinToken::query()
            ->where('device_business_id', $business->id)
            ->where('token_hash', $this->tokens->hash($plaintext))
            ->first();
    }

    /**
     * Record the bootstrap handoff an owner uploaded against a join token
     * (Decision 13): the pull cursor `C` (the owner's OWN local cursor, read
     * before its VACUUM), the transient snapshot path, and the owner-computed
     * SHA-256. The snapshot bytes themselves live on the private disk; this only
     * records where and what.
     */
    public function attachBootstrap(DeviceJoinToken $token, int $cursor, string $snapshotPath, string $sha256): DeviceJoinToken
    {
        $token->forceFill([
            'bootstrap_cursor' => $cursor,
            'snapshot_path' => $snapshotPath,
            'snapshot_sha256' => $sha256,
        ])->save();

        return $token;
    }

    /**
     * Redeem a join token: the joining device obtains its durable per-device sync
     * credential and the seed to catch up with the shop.
     *
     * Enforces, in order: a stable device id (Decision 5 rejects the legacy shared
     * fallback), a usable token, and the seat allowance (Decision 3 — counted at
     * the business level, revoked seats freeing their slot). A device re-enrolling
     * under the same id reuses its slot and rotates its credential rather than
     * consuming a second seat. The seat's `app_name` is taken from the business,
     * never from the joining device.
     */
    public function enroll(string $joinTokenPlaintext, string $deviceId, ?string $pushToken = null, ?string $name = null): EnrolledSeat
    {
        if ($deviceId === DeviceSubscription::FALLBACK_DEVICE_ID) {
            throw SyncException::fallbackDeviceRejected();
        }

        $token = $this->findUsableJoinToken($joinTokenPlaintext);

        if ($token === null) {
            throw SyncException::invalidJoinToken();
        }

        return DB::transaction(function () use ($token, $deviceId, $pushToken, $name): EnrolledSeat {
            $business = DeviceBusiness::query()
                ->whereKey($token->device_business_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Look again now that we have the lock: another phone may have used this
            // token a moment ago, or a recovery code may have cancelled it (5c).
            if (! $token->refresh()->isUsable()) {
                throw SyncException::invalidJoinToken();
            }

            $existing = $business->seats()->where('device_id', $deviceId)->first();

            // The main phone cannot join as a member: its seat would lose the owner
            // role, and the shop would have no main phone left (5c). Refused before the
            // join token is used up, so the right phone can still use it.
            if ($existing !== null && $existing->isOwner() && $existing->isActive()) {
                throw SyncException::ownerProofRequired();
            }

            // A brand-new device (or a previously revoked one being re-admitted)
            // must fit under the allowance; a device already holding a live seat
            // just rotates its credential and keeps its slot.
            if (! ($existing !== null && $existing->isActive()) && ! $business->hasSeatAvailable()) {
                throw SyncException::allowanceExceeded();
            }

            $seat = $existing ?? new DeviceSeat;
            $plaintext = $this->seatTokens->replace($seat);
            // A re-enroll keeps any owner-set name; a fresh seat takes the joiner's
            // proposal (its phone model, typically).
            $resolvedName = $existing !== null
                ? ($existing->name ?? DeviceSeat::normalizeName($name))
                : DeviceSeat::normalizeName($name);
            $seat->forceFill([
                'device_business_id' => $business->id,
                'app_name' => $business->app_name,
                'device_id' => $deviceId,
                'node_id' => DeviceSeat::nodeIdFor($deviceId),
                'role' => DeviceSeat::ROLE_MEMBER,
                'name' => $resolvedName,
                'push_token' => $pushToken,
                'revoked_at' => null,
            ])->save();

            $token->forceFill(['consumed_at' => Carbon::now()])->save();

            // Cover the joining device under the owner's subscription (ADR 0011,
            // Decision 2): link — or, for a brand-new handset, create — its
            // device_subscriptions row against this business, so check_device
            // reads the business's licence and the joiner never has to buy its own.
            $this->linkDeviceToBusiness($business, $deviceId);

            return new EnrolledSeat($seat, $plaintext, $this->handoffFor($token));
        });
    }

    /**
     * Bind the joining device's licensing row to the business (ADR 0011, Decision 2).
     *
     * If the device already registered (it called create_device first and took a
     * trial), its existing row is simply linked — no duplicate, and its own trial
     * state stops mattering because the business now governs it. If it never
     * registered (a first-run "join a shop", the case that matters), a minimal row
     * is created: it carries no name or phone — we do not invent them, the shop is
     * already registered by the owner — and it is NOT granted a trial of its own
     * (that path runs only through registration). Both are idempotent on re-enroll.
     */
    private function linkDeviceToBusiness(DeviceBusiness $business, string $deviceId): void
    {
        $device = DeviceSubscription::query()
            ->forDevice($deviceId, $business->app_name)
            ->lockForUpdate()
            ->first();

        if ($device !== null) {
            if ($device->business_id !== $business->id) {
                $device->forceFill(['business_id' => $business->id])->save();
            }

            return;
        }

        (new DeviceSubscription)->forceFill([
            'app_name' => $business->app_name,
            'device_id' => $deviceId,
            'business_id' => $business->id,
            'is_verified' => false,
        ])->save();
    }

    /**
     * Revoke a member seat (owner action). The owner seat is the business anchor
     * and is refused (R1). Idempotent. Revocation is not a remote wipe (R2) — it
     * only stops the credential from authenticating and frees its allowance slot.
     */
    public function revokeSeat(DeviceSeat $seat): DeviceSeat
    {
        if ($seat->isOwner()) {
            throw SyncException::ownerSeatNonRevocable();
        }

        if ($seat->revoked_at === null) {
            $seat->forceFill(['revoked_at' => Carbon::now()])->save();
        }

        return $seat;
    }

    /**
     * Rename a seat (owner action). Unlike revoke, the owner seat is a valid
     * target — an owner names its own till. The name is normalised (trimmed,
     * capped, blank → null), so passing null or "" clears it back to unnamed.
     */
    public function renameSeat(DeviceSeat $seat, ?string $name): DeviceSeat
    {
        $seat->forceFill(['name' => DeviceSeat::normalizeName($name)])->save();

        return $seat;
    }

    /**
     * Store the FCM token the doorbell uses to wake one seat (ADR 0011, 9a). The
     * id must come from the authenticated seat, never from a request, so a phone
     * can only ever change itself.
     */
    public function storePushToken(int $seatId, string $pushToken): DeviceSeat
    {
        $seat = DeviceSeat::query()->findOrFail($seatId);
        $seat->forceFill(['push_token' => $pushToken])->save();

        return $seat;
    }

    /**
     * A business's seats, newest first. Bounded set (a shop holds a handful).
     *
     * @return Collection<int, DeviceSeat>
     */
    public function seatsFor(DeviceBusiness $business): Collection
    {
        return $business->seats()->latest()->get();
    }

    private function findUsableJoinToken(string $plaintext): ?DeviceJoinToken
    {
        $token = DeviceJoinToken::query()
            ->where('token_hash', $this->tokens->hash($plaintext))
            ->first();

        return $token !== null && $token->isUsable() ? $token : null;
    }

    private function handoffFor(DeviceJoinToken $token): BootstrapHandoff
    {
        $cursor = $token->bootstrap_cursor ?? 0;

        if ($token->snapshot_path === null || $token->snapshot_sha256 === null) {
            return new BootstrapHandoff($cursor);
        }

        $ttlMinutes = Config::integer('device-subscriptions.sync.snapshot_url_ttl_minutes');

        $url = URL::temporarySignedRoute(
            'api.v1.sync.bootstrap',
            Carbon::now()->addMinutes($ttlMinutes),
            ['joinToken' => $token->uuid],
        );

        return new BootstrapHandoff($cursor, $url, $token->snapshot_sha256);
    }
}
