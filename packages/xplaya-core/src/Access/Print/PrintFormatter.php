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
