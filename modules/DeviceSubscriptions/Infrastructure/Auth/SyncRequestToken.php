<?php

namespace Modules\DeviceSubscriptions\Infrastructure\Auth;

use Illuminate\Http\Request;

/**
 * Where a sync token stands in a request: `Authorization: Bearer`, or `X-Sync-Token`
 * (ADR 0011). One place, so the guard, the removed-phone check and the main phone's
 * proof always read the same token.
 */
final class SyncRequestToken
{
    public static function from(Request $request): ?string
    {
        $token = $request->bearerToken() ?? $request->header('X-Sync-Token');

        return is_string($token) && $token !== '' ? $token : null;
    }
}
