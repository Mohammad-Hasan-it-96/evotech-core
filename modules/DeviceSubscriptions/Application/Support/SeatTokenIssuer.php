<?php

namespace Modules\DeviceSubscriptions\Application\Support;

use Illuminate\Support\Carbon;
use Modules\DeviceSubscriptions\Domain\Models\DeviceSeat;

/**
 * Puts a new sync token on a seat, together with the marks that the lost-answer rules
 * read (ADR 0011, 5c). Every new token is made here, so the marks always describe the
 * token they stand next to.
 *
 * Each method only fills the model. The caller saves it with its own changes, inside
 * its own transaction. The return value is the plaintext, shown to the phone once.
 */
final class SeatTokenIssuer
{
    public function __construct(private readonly SyncTokenGenerator $tokens) {}

    /**
     * A new token; the marks stay as they are. For the first link (a new seat has no
     * marks yet) and for a repeated request (its 15 minutes must not start again).
     */
    public function put(DeviceSeat $seat): string
    {
        $generated = $this->tokens->generateSeatToken();

        $seat->forceFill([
            'prefix' => $generated->prefix,
            'token_hash' => $generated->hash,
            'token_first_used_at' => null,
            'last_used_at' => Carbon::now(),
        ]);

        return $generated->plaintext;
    }

    /** A new token after a code. The old token stops at once, also as a proof. */
    public function replace(DeviceSeat $seat): string
    {
        $seat->forceFill([
            'previous_token_hash' => null,
            'token_changed_at' => Carbon::now(),
        ]);

        return $this->put($seat);
    }

    /**
     * A new token after the phone proved itself with the current one. The current one
     * stays a proof for a few minutes, in case our answer gets lost.
     */
    public function renew(DeviceSeat $seat): string
    {
        $seat->forceFill([
            'previous_token_hash' => $seat->token_hash,
            'token_changed_at' => Carbon::now(),
        ]);

        return $this->put($seat);
    }
}
