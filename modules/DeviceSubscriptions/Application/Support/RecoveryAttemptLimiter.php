<?php

namespace Modules\DeviceSubscriptions\Application\Support;

use Closure;
use Illuminate\Cache\RateLimiter;
use Modules\DeviceSubscriptions\Application\DTO\EnrolledSeat;
use Modules\DeviceSubscriptions\Domain\Exceptions\SyncException;

/**
 * Limits how many wrong recovery codes can be tried (ADR 0011, 5c). The `sync` limiter
 * allows 120 calls a minute, which is far too many guesses.
 *
 * A wrong code matches no shop, so tries are counted per phone and per network address.
 * The phone's counter includes the address: a device_id is not secret, and a stranger
 * who sends wrong codes with it must not lock the shop out.
 *
 * Every try is counted first and taken back when the code was not wrong. Counting only
 * afterwards would let many requests at the same moment slip through. A burst at the
 * very start of a window can still get a few tries more, because of how Laravel starts
 * a counter. With 32^8 possible codes that makes no difference.
 *
 * Call this outside a database transaction. The cache can live in the same database,
 * and the rollback after a wrong code would undo the count.
 */
final class RecoveryAttemptLimiter
{
    private const WINDOW_SECONDS = 15 * 60;

    private const PER_PHONE = 5;

    private const PER_ADDRESS = 30;

    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * @param  Closure(): EnrolledSeat  $attempt
     *
     * @throws SyncException
     */
    public function guard(string $deviceId, string $ip, Closure $attempt): EnrolledSeat
    {
        $limits = [
            // Hashed, because a device_id can be longer than a cache key may be.
            'recovery-phone|'.sha1($deviceId.'|'.$ip) => self::PER_PHONE,
            'recovery-address|'.$ip => self::PER_ADDRESS,
        ];

        $counted = [];
        $wrongCode = false;

        try {
            foreach ($limits as $key => $max) {
                $counted[] = $key;

                if ($this->limiter->hit($key, self::WINDOW_SECONDS) > $max) {
                    throw SyncException::tooManyWrongCodes();
                }
            }

            return $attempt();
        } catch (SyncException $e) {
            $wrongCode = $e->errorCode === SyncException::INVALID_RECOVERY_CODE;

            throw $e;
        } finally {
            if (! $wrongCode) {
                foreach ($counted as $key) {
                    $this->limiter->decrement($key, self::WINDOW_SECONDS);
                }
            }
        }
    }
}
