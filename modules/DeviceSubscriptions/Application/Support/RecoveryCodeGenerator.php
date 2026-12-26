<?php

namespace Modules\DeviceSubscriptions\Application\Support;

use Illuminate\Support\Facades\Config;

/**
 * Makes and hashes the one-time recovery codes (ADR 0011, 5c). The plaintext is shown
 * to staff once and never stored.
 */
final class RecoveryCodeGenerator
{
    /** The referral codes' alphabet: no 0/O and no 1/I, because people read codes aloud. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const LENGTH = 8;

    public function generate(): string
    {
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    /**
     * What is stored and looked up. The app key is part of it: with a plain hash, a
     * copy of the table would be enough to find a code by trying all of them.
     */
    public function hash(string $code): string
    {
        return hash_hmac('sha256', 'device-recovery-code|'.$this->normalize($code), Config::string('app.key'));
    }

    /**
     * Only Latin letters and digits count. Small letters, spaces, dashes and Arabic
     * digits are fine, and so are the invisible direction marks that come along when
     * a code is copied from an Arabic chat.
     */
    private function normalize(string $typed): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', LatinDigits::in($typed)));
    }
}
