<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** Writes a phone with its country code, "+56912345678". What does not look like a phone is left as it came. */
final class PhoneNumber
{
    public static function normalize(string $raw, string $countryCode): string
    {
        $raw = trim($raw);
        $digits = (string) preg_replace('/\D+/', '', $raw);
        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return $raw;
        }
        if (str_starts_with($raw, '+')) {
            return '+' . $digits;
        }
        if (str_starts_with($digits, '00')) {
            return '+' . substr($digits, 2);
        }
        if ($countryCode !== '' && str_starts_with($digits, $countryCode) && strlen($digits) > 9) {
            return '+' . $digits;
        }
        $national = ltrim($digits, '0');

        return $countryCode !== '' && strlen($national) >= 8 && strlen($national) <= 9 ? '+' . $countryCode . $national : $raw;
    }
}
