<?php

namespace Modules\DeviceSubscriptions\Application\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Domain\Contracts\AuditLogger;
use Modules\DeviceSubscriptions\Application\DTO\BootstrapHandoff;
use Modules\DeviceSubscriptions\Application\DTO\EnrolledSeat;
use Modules\DeviceSubscriptions\Application\DTO\IssuedRecoveryCode;
use Modules\DeviceSubscriptions\Application\Support\RecoveryCodeGenerator;
use Modules\DeviceSubscriptions\Application\Support\SeatTokenIssuer;
use Modules\DeviceSubscriptions\Domain\Exceptions\SyncException;
use Modules\DeviceSubscriptions\Domain\Models\DeviceBusiness;
use Modules\DeviceSubscriptions\Domain\Models\DeviceJoinToken;
use Modules\DeviceSubscriptions\Domain\Models\DeviceRecoveryCode;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSeat;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSubscription;

/**
 * Recovery codes: how a shop gets its main phone back after a reinstall, or moves to
 * a new handset (ADR 0011, 5c).
 *
 * Staff create a code in the dashboard and send it to the shop's own phone number. The
 * phone that sends the code becomes the main phone of that shop, and the old one is
 * closed. A shop in use always has exactly one active owner seat: a code can move it,
 * and nothing can remove it (R1).
 *
 * The code is the whole proof. So it is never logged, only its HMAC is stored, and
 * the number it goes to is the shop's own copy, which the app cannot change.
 */
final class SyncRecoveryService
{
    public function __construct(
        private readonly RecoveryCodeGenerator $codes,
        private readonly SeatTokenIssuer $seatTokens,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Create a code for the shop this device belongs to (staff action). The new code
     * cancels the one before it, because only a shop's newest code counts.
     *
     * @throws SyncException
     */
    public function createCode(DeviceSubscription $device, ?string $createdBy): IssuedRecoveryCode
    {
        return DB::transaction(function () use ($device, $createdBy): IssuedRecoveryCode {
            $business = $this->lockShopOf($device);
            $sendTo = $business->owner_phone;

            if ($sendTo === null) {
                throw SyncException::shopPhoneMissing();
            }

            $plaintext = $this->codes->generate();

            $code = DeviceRecoveryCode::query()->create([
                'device_business_id' => $business->id,
                'code_hash' => $this->codes->hash($plaintext),
                'expires_at' => Carbon::now()->addHours(DeviceRecoveryCode::LIFETIME_HOURS),
                'created_by' => $createdBy,
            ]);

            $this->audit->log('device_recovery_code.created', 'device_business', $business->uuid, [
                'app_name' => $business->app_name,
                'device_subscription' => $device->uuid,
                'send_to' => $sendTo,
                'profile_phone' => $device->phone,
                'expires_at' => $code->expires_at->toIso8601String(),
            ]);

            return new IssuedRecoveryCode($code, $plaintext, $business, $sendTo, $device->phone);
        });
    }

    /**
     * Change the number a shop's recovery codes are sent to (staff action). A code that
     * is still open went to the old number, so it stops here.
     *
     * @throws SyncException
     */
    public function changeShopPhone(DeviceSubscription $device, string $phone): DeviceBusiness
    {
        return DB::transaction(function () use ($device, $phone): DeviceBusiness {
            $business = $this->lockShopOf($device);
            $before = $business->owner_phone;

            if ($before === $phone) {
                return $business;
            }

            $business->forceFill(['owner_phone' => $phone])->save();

            DeviceRecoveryCode::query()
                ->where('device_business_id', $business->id)
                ->whereNull('used_at')
                ->where('expires_at', '>', Carbon::now())
                ->update(['expires_at' => Carbon::now()]);

            $this->audit->log('device_business.phone_changed', 'device_business', $business->uuid, [
                'app_name' => $business->app_name,
                'device_subscription' => $device->uuid,
                'from' => $before,
                'to' => $phone,
            ]);

            return $business;
        });
    }

    /**
     * Use a code: this phone becomes the main phone of the code's shop.
     *
     * It may be the same phone after a reinstall or another handset. The shop's
     * subscription may have ended: it gets its data back, and selling stays locked as
     * usual (Decision 10). When anything is refused, nothing changes.
     *
     * @throws SyncException
     */
    public function recover(
        string $appName,
        string $deviceId,
        string $typedCode,
        ?string $pushToken = null,
        ?string $name = null,
    ): EnrolledSeat {
        if (DeviceSubscription::isFallbackId($deviceId)) {
            throw SyncException::fallbackDeviceRejected();
        }

        $hash = $this->codes->hash($typedCode);
        $businessId = DeviceRecoveryCode::query()->where('code_hash', $hash)->value('device_business_id');

        if ($businessId === null) {
            throw SyncException::invalidRecoveryCode();
        }

        return DB::transaction(function () use ($businessId, $hash, $appName, $deviceId, $pushToken, $name): EnrolledSeat {
            // The lock on the shop makes two phones with the same code wait for each
            // other. Everything below is read after it, so the second one finds the
            // code already used.
            $business = DeviceBusiness::query()->whereKey($businessId)->forApp($appName)->lockForUpdate()->first();
            $code = DeviceRecoveryCode::query()->where('device_business_id', $businessId)->latest('id')->first();

            if ($business === null || $code === null || ! hash_equals($code->code_hash, $hash)) {
                throw SyncException::invalidRecoveryCode();
            }

            $main = $business->seats()
                ->active()
                ->where('role', DeviceSeat::ROLE_OWNER)
                ->first();

            // Our first answer to this phone may be lost: only the token changes again.
            if ($main?->device_id === $deviceId && $code->wasJustUsedBy($deviceId) && $main->answerMayBeLost()) {
                return $this->seatWithToken($main, $this->seatTokens->put($main), $business, $pushToken, $name);
            }

            if (! $code->isOpen()) {
                throw SyncException::invalidRecoveryCode();
            }

            $leftShops = $this->leaveOtherShops($deviceId, $business);
            $old = $main?->device_id === $deviceId ? null : $main;

            // Closed as a member, so its token gets DEVICE_REVOKED, and a join code can
            // bring this phone back later.
            $old?->forceFill([
                'role' => DeviceSeat::ROLE_MEMBER,
                'revoked_at' => Carbon::now(),
            ])->save();

            $seat = $business->seats()->where('device_id', $deviceId)->first() ?? new DeviceSeat;
            $seat->forceFill([
                'device_business_id' => $business->id,
                'app_name' => $business->app_name,
                'device_id' => $deviceId,
                'node_id' => DeviceSeat::nodeIdFor($deviceId),
                'role' => DeviceSeat::ROLE_OWNER,
                'revoked_at' => null,
            ]);
            $enrolled = $this->seatWithToken($seat, $this->seatTokens->replace($seat), $business, $pushToken, $name);

            $this->moveLicence($business, $old?->device_id, $deviceId);

            // The old phone may be stolen: a join code it made just before must not
            // bring anybody in after it is closed.
            $this->cancelJoinTokens($business->id);

            $code->update(['used_at' => Carbon::now(), 'used_by_device_id' => $deviceId]);

            $this->audit->log('device_recovery_code.used', 'device_business', $business->uuid, [
                'app_name' => $business->app_name,
                'device_id' => $deviceId,
                'old_device_id' => $old?->device_id,
                'left_shops' => $leftShops,
                'plan_id' => $business->plan_id,
                'expires_at' => $business->expires_at?->toIso8601String(),
            ]);

            return $enrolled;
        }, attempts: 3);
    }

    /**
     * The shop a staff action on this device means, locked for the rest of the
     * transaction.
     *
     * The main seat is asked before the licensing row, because joining another shop
     * re-links that row.
     */
    private function lockShopOf(DeviceSubscription $device): DeviceBusiness
    {
        $mainSeat = DeviceSeat::query()
            ->mainPhone((string) $device->device_id, (string) $device->app_name)
            ->latest('id')
            ->first();

        $businessId = $mainSeat !== null ? $mainSeat->device_business_id : $device->business_id;

        if ($businessId === null) {
            throw SyncException::shopNotLinked();
        }

        return DeviceBusiness::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
    }

    /**
     * Close this phone's main seat in every other shop: a shop it opened by mistake.
     * Left open, the phone's next link would bring it back there.
     *
     * A shop with other active phones is not a mistake. They would lose their main
     * phone, so the code is refused and stays usable.
     *
     * @return list<string> the uuids of the closed shops
     */
    private function leaveOtherShops(string $deviceId, DeviceBusiness $business): array
    {
        $left = [];

        $seats = DeviceSeat::query()
            ->mainPhone($deviceId, $business->app_name)
            ->where('device_business_id', '!=', $business->id)
            ->lockForUpdate()
            ->get();

        foreach ($seats as $seat) {
            // Locked, so that no phone can join it at this moment.
            $other = DeviceBusiness::query()->whereKey($seat->device_business_id)->lockForUpdate()->firstOrFail();

            if ($other->seats()->active()->whereKeyNot($seat->id)->lockForUpdate()->exists()) {
                throw SyncException::ownsAnotherShop();
            }

            $seat->forceFill(['revoked_at' => Carbon::now()])->save();
            $this->cancelJoinTokens($other->id);

            $left[] = $other->uuid;
        }

        return $left;
    }

    /** Save the main seat with its new token, and tell the phone where the log stands. */
    private function seatWithToken(DeviceSeat $seat, string $plaintext, DeviceBusiness $business, ?string $pushToken, ?string $name): EnrolledSeat
    {
        $seat->forceFill([
            'push_token' => $pushToken ?? $seat->push_token,
            // A name that the owner chose always wins — only fill a blank one.
            'name' => $seat->name ?? DeviceSeat::normalizeName($name),
        ])->save();

        return new EnrolledSeat($seat, $plaintext, new BootstrapHandoff($business->last_seq));
    }

    /**
     * The licence follows the shop to its main phone, so a renewal and the reminders
     * go on there. The business row is the source: it governs every phone of the shop
     * (Decision 2).
     *
     * The old phone keeps its link but loses its own licence. Otherwise it could open
     * another shop on a plan that was paid once.
     */
    private function moveLicence(DeviceBusiness $business, ?string $oldDeviceId, string $newDeviceId): void
    {
        $old = $oldDeviceId !== null ? $this->lockLicence($oldDeviceId, $business->app_name) : null;

        $new = $this->lockLicence($newDeviceId, $business->app_name)
            ?? (new DeviceSubscription)->forceFill(['app_name' => $business->app_name, 'device_id' => $newDeviceId]);

        // The customer may have paid on the new phone before asking for the old data.
        if ($new->plan_id !== null && $this->endsLater($new, $business)) {
            $business->takePlan($new->plan_id, $new->expires_at);
        }

        $new->forceFill([
            'business_id' => $business->id,
            'is_verified' => $business->is_verified,
            'plan_id' => $business->plan_id,
            'expires_at' => $business->expires_at,
            'trial_expires_at' => $business->trial_expires_at,
            'full_name' => filled($new->full_name) ? $new->full_name : $old?->full_name,
            'phone' => filled($new->phone) ? $new->phone : $business->owner_phone,
        ])->save();

        $old?->forceFill([
            'is_verified' => false,
            'plan_id' => null,
            // A row that once had a trial must keep an end date, or it would read as a
            // lifetime licence (see DeviceSubscription::booted()).
            'expires_at' => $old->trial_expires_at,
            // The expiry reminders go to every row with a push token.
            'fcm_token' => null,
        ])->save();
    }

    /** True when this device's own licence is live and runs longer than the shop's. */
    private function endsLater(DeviceSubscription $device, DeviceBusiness $business): bool
    {
        if (! $device->isActive()) {
            return false;
        }

        if (! $business->isActive()) {
            return true;
        }

        // No end date means that it never ends.
        return $business->expires_at !== null
            && ($device->expires_at === null || $device->expires_at->isAfter($business->expires_at));
    }

    private function lockLicence(string $deviceId, string $appName): ?DeviceSubscription
    {
        return DeviceSubscription::query()->forDevice($deviceId, $appName)->lockForUpdate()->first();
    }

    private function cancelJoinTokens(int $businessId): void
    {
        DeviceJoinToken::query()
            ->where('device_business_id', $businessId)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', Carbon::now())
            ->update(['expires_at' => Carbon::now()]);
    }
}
