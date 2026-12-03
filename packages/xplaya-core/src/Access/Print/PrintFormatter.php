<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

/**
 * Number, money and date formatting for print templates. Nothing here reads
 * a global setting: the template decides the format every time, through the
 * arguments of the filter. A null, empty or non-numeric value gives '' (an
 * optional field with no data is the normal state of a record); a date that
 * cannot be read is returned as it came.
 */
final class PrintFormatter
{
    /** "1.234,50": decimals, decimal separator, thousands separator. */
    public static function number(mixed $value, mixed $decimals = 0, string $decimalSeparator = ',', string $thousandsSeparator = '.'): string
    {
        $number = self::numeric($value);
        $decimals = self::decimals($decimals);
        if ($number === null || $decimals === null) {
            return '';
        }

        // round() first: a value like -0.4 shown with no decimals is "0", never "-0".
        $rounded = round($number, $decimals);

        return number_format($rounded == 0.0 ? 0.0 : $rounded, $decimals, $decimalSeparator, $thousandsSeparator);
    }

    /** The amount with its symbol in front: "$1.234". */
    public static function money(mixed $value, mixed $decimals = 0, string $symbol = '$', string $decimalSeparator = ',', string $thousandsSeparator = '.'): string
    {
        $formatted = self::number($value, $decimals, $decimalSeparator, $thousandsSeparator);
        if ($formatted === '') {
            return '';
        }

        return str_starts_with($formatted, '-') ? '-' . $symbol . substr($formatted, 1) : $symbol . $formatted;
    }

    /** The value is already a percentage: 12.5 -> "12,5%". */
    public static function percent(mixed $value, mixed $decimals = 0, string $decimalSeparator = ',', string $thousandsSeparator = '.'): string
    {
        $formatted = self::number($value, $decimals, $decimalSeparator, $thousandsSeparator);

        return $formatted === '' ? '' : $formatted . '%';
    }

    /** Fills on the left up to $length characters: folios "000123". */
    public static function padLeft(mixed $value, mixed $length, string $fill = '0'): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $length = is_int($length) ? $length : (is_numeric($length) ? (int) $length : 0);
        if ($text === '' || $fill === '' || $length <= 0) {
            return $text;
        }
        $length = min($length, 200);
        $missing = $length - mb_strlen($text);

        return $missing <= 0 ? $text : mb_substr(str_repeat($fill, (int) ceil($missing / mb_strlen($fill))), 0, $missing) . $text;
    }

    /** A date, a time or both, written with a PHP date format ("d-m-Y"). */
    public static function date(mixed $value, string $format = 'd-m-Y'): string
    {
        if (!is_string($value) || trim($value) === '') {
            return '';
        }
        $value = trim($value);

        try {
            return (new \DateTimeImmutable($value))->format($format);
        } catch (\Exception) {
            return $value;
        }
    }

    public static function time(mixed $value, string $format = 'H:i'): string
    {
        return self::date($value, $format);
    }

    public static function dateTime(mixed $value, string $format = 'd-m-Y H:i'): string
    {
        return self::date($value, $format);
    }

    private const UNITS = [
        'cero', 'uno', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve', 'diez',
        'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve', 'veinte',
        'veintiuno', 'veintidós', 'veintitrés', 'veinticuatro', 'veinticinco', 'veintiséis', 'veintisiete', 'veintiocho', 'veintinueve',
    ];

    private const TENS = [3 => 'treinta', 4 => 'cuarenta', 5 => 'cincuenta', 6 => 'sesenta', 7 => 'setenta', 8 => 'ochenta', 9 => 'noventa'];

    private const HUNDREDS = [1 => 'ciento', 2 => 'doscientos', 3 => 'trescientos', 4 => 'cuatrocientos', 5 => 'quinientos', 6 => 'seiscientos', 7 => 'setecientos', 8 => 'ochocientos', 9 => 'novecientos'];

    /** Largest whole number written out; anything beyond gives ''. */
    private const MAX_IN_WORDS = 999_999_999_999;

    /**
     * The amount written in Spanish words, for cheques and receipts:
     * 1234 -> "mil doscientos treinta y cuatro". The value is rounded to a
     * whole number. With a unit it follows the number and agrees with it
     * ("un peso", "veintiún pesos", "un millón de pesos"); give the plural as
     * the second argument when it is not the singular plus an "s" (that is the
     * default only when the singular is one word ending in a vowel).
     */
    public static function inWords(mixed $value, mixed $singular = '', mixed $plural = null): string
    {
        $number = self::numeric($value);
        if ($number === null) {
            return '';
        }
        $whole = (int) round(abs($number));
        if ($whole > self::MAX_IN_WORDS) {
            return '';
        }

        $unit = is_string($singular) ? trim($singular) : '';
        $words = self::wordsBelowTrillion($whole, $unit !== '');
        if ($unit !== '') {
            $plural = is_string($plural) && trim($plural) !== '' ? trim($plural) : (preg_match('/^\p{L}+[aeiouáéíóú]$/iu', $unit) === 1 ? $unit . 's' : $unit);
            $words .= ($whole !== 0 && $whole % 1_000_000 === 0 ? ' de ' : ' ') . ($whole === 1 ? $unit : $plural);
        }

        return ($number < 0 && $whole !== 0 ? 'menos ' : '') . $words;
    }

    /** @param bool $beforeNoun "uno" becomes "un" when something follows it */
    private static function wordsBelowTrillion(int $n, bool $beforeNoun): string
    {
        if ($n === 0) {
            return self::UNITS[0];
        }

        $millions = intdiv($n, 1_000_000);
        $rest = $n % 1_000_000;
        $parts = [];

        if ($millions > 0) {
            // 1.000.000.000 is "mil millones", never "un mil millones".
            $parts[] = $millions === 1 ? 'un millón' : self::thousands($millions, true) . ' millones';
        }
        if ($rest > 0) {
            $parts[] = self::thousands($rest, $beforeNoun);
        }

        return implode(' ', $parts);
    }

    /** 1..999.999 written out; $apocope turns a final "uno" into "un". */
    private static function thousands(int $n, bool $apocope): string
    {
        $thousands = intdiv($n, 1000);
        $rest = $n % 1000;
        $parts = [];

        if ($thousands > 0) {
            $parts[] = $thousands === 1 ? 'mil' : self::hundreds($thousands, true) . ' mil';
        }
        if ($rest > 0) {
            $parts[] = self::hundreds($rest, $apocope);
        }

        return implode(' ', $parts);
    }

    /** 1..999 written out. */
    private static function hundreds(int $n, bool $apocope): string
    {
        if ($n === 100) {
            return 'cien';
        }

        $text = $n >= 100 ? self::HUNDREDS[intdiv($n, 100)] : '';
        $rest = $n % 100;
        if ($rest > 0) {
            $text .= ($text === '' ? '' : ' ');
            if ($rest <= 29) {
                $text .= self::UNITS[$rest];
            } else {
                $text .= self::TENS[intdiv($rest, 10)] . ($rest % 10 > 0 ? ' y ' . self::UNITS[$rest % 10] : '');
            }
        }

        if ($apocope) {
            $text = preg_replace(['/veintiuno$/u', '/\buno$/u'], ['veintiún', 'un'], $text) ?? $text;
        }

        return $text;
    }

    /**
     * Sum of one field over a list of records (or plain arrays); what is not
     * a number counts as zero.
     *
     * @param iterable<mixed>|mixed $records
     */
    public static function sumBy(mixed $records, mixed $field): float
    {
        if (!is_iterable($records) || !is_string($field) || $field === '') {
            return 0.0;
        }

        $sum = 0.0;
        foreach ($records as $record) {
            $raw = $record instanceof PrintRecord ? $record->raw() : (is_array($record) ? $record : []);
            $sum += self::numeric($raw[$field] ?? null) ?? 0.0;
        }

        return round($sum, 6);
    }

    private static function numeric(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }
        if (is_string($value) && is_numeric(trim($value))) {
            return (float) trim($value);
        }

        return null;
    }

    private static function decimals(mixed $decimals): ?int
    {
        $decimals = is_numeric($decimals) ? (int) $decimals : null;

        return $decimals === null || $decimals < 0 ? null : min($decimals, 10);
    }
}
