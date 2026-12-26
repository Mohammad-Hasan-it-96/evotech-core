<?php

namespace Modules\DeviceSubscriptions\Application\DTO;

use Modules\DeviceSubscriptions\Application\Support\LatinDigits;
use Modules\DeviceSubscriptions\Domain\Models\DeviceBusiness;
use Modules\DeviceSubscriptions\Domain\Models\DeviceRecoveryCode;

/**
 * A new recovery code for staff: the record, the one-time plaintext, the shop it opens
 * and the only number it may be sent to. The plaintext is never stored.
 */
final readonly class IssuedRecoveryCode
{
    public function __construct(
        public DeviceRecoveryCode $code,
        public string $plaintext,
        public DeviceBusiness $business,
        public string $sendTo,
        public ?string $profilePhone,
    ) {}

    /**
     * True when the profile of the opened device shows another number than the shop's
     * own. Only digits are compared, so spaces, dashes and Arabic digits make no
     * difference.
     */
    public function phonesDiffer(): bool
    {
        return filled($this->profilePhone)
            && self::digits((string) $this->profilePhone) !== self::digits($this->sendTo);
    }

    private static function digits(string $phone): string
    {
        return (string) preg_replace('/\D+/', '', LatinDigits::in($phone));
    }
}
