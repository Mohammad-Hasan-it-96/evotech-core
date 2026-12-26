<?php

namespace Modules\DeviceSubscriptions\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ApiController;
use Modules\Core\Http\Responses\ApiResponse;
use Modules\DeviceSubscriptions\Application\Services\SyncRecoveryService;
use Modules\DeviceSubscriptions\Domain\Exceptions\SyncException;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSubscription;
use Modules\DeviceSubscriptions\Http\Requests\UpdateShopPhoneRequest;
use Modules\Users\Domain\Models\User;

/**
 * Staff actions on the shop behind a device (ADR 0011, 5c), behind auth:sanctum: a
 * recovery code for a main phone that lost its shop, and the only number such a code
 * may be sent to.
 */
final class DeviceShopController extends ApiController
{
    public function __construct(private readonly SyncRecoveryService $recovery) {}

    /**
     * POST /api/v1/device-subscriptions/{deviceSubscription}/recovery-code.
     *
     * Whoever types this code gets the whole shop. So send it to `send_to` only, never
     * to the person who is asking. `profile_phone` is the number in the app's profile,
     * which the app can change: `phones_differ` is a warning. `shop_is_empty` is the
     * other one: a new phone often opened an empty shop by mistake, and the right shop
     * is then the one of the old phone.
     */
    public function createRecoveryCode(Request $request, DeviceSubscription $deviceSubscription): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        try {
            $issued = $this->recovery->createCode($deviceSubscription, $user?->uuid);
        } catch (SyncException $e) {
            // No shop, or no number: always 422. Written out for the API document.
            return ApiResponse::error($e->errorCode, $e->getMessage(), status: 422);
        }

        return $this->created([
            'code' => $issued->plaintext,
            'expires_at' => $issued->code->expires_at->toIso8601String(),
            'send_to' => $issued->sendTo,
            'profile_phone' => $issued->profilePhone,
            'phones_differ' => $issued->phonesDiffer(),
            'shop_is_empty' => $issued->business->last_seq === 0,
        ]);
    }

    /**
     * PATCH /api/v1/device-subscriptions/{deviceSubscription}/shop-phone.
     *
     * Changes only the shop's own number, not the profile. A recovery code that is
     * still open stops working, because it went to the old number.
     */
    public function updatePhone(UpdateShopPhoneRequest $request, DeviceSubscription $deviceSubscription): JsonResponse
    {
        try {
            $business = $this->recovery->changeShopPhone($deviceSubscription, $request->string('phone')->value());
        } catch (SyncException $e) {
            // No shop, or no number: always 422. Written out for the API document.
            return ApiResponse::error($e->errorCode, $e->getMessage(), status: 422);
        }

        return $this->ok(['shop_phone' => $business->owner_phone]);
    }
}
