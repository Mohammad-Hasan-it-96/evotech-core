<?php

namespace Modules\DeviceSubscriptions\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\ApiResponse;
use Modules\DeviceSubscriptions\Application\Services\SyncEnrollmentService;
use Modules\DeviceSubscriptions\Infrastructure\Auth\SyncRequestToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells a removed phone that it was removed: 401 `DEVICE_REVOKED` instead of the
 * general `UNAUTHENTICATED` (ADR 0011, 5c). The app needs the difference, because an
 * unknown token can have other reasons.
 *
 * It stands in front of `auth:device-sync` and not inside the guard: the `sync` limiter
 * also runs the guard on the public routes, and a removed phone must be able to come
 * back there with a code.
 *
 * {@see AuthenticatesRequests} is an empty marker. Laravel sorts middleware by it, and
 * without it `auth` would be moved in front of this check.
 */
final class RejectRevokedSeat implements AuthenticatesRequests
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly SyncEnrollmentService $enrollment,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = SyncRequestToken::from($request);

        // The guard is asked first, so a working phone costs no extra query.
        if ($token !== null
            && $this->auth->guard('device-sync')->guest()
            && $this->enrollment->isRevokedToken($token)) {
            return ApiResponse::error('DEVICE_REVOKED', 'This device was removed from its shop.', status: 401);
        }

        return $next($request);
    }
}
