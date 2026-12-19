<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * How a rule compares what a record holds with what the rule says.
 *
 * The two sides rarely have the same PHP type: the database hands back a
 * DECIMAL as the string "10.00", a rule written as JSON says 10, a checkbox
 * arrives as 1, "1" or true. Comparing with == would get some of those wrong
 * in surprising ways ("abc" == 0 was true before PHP 8), and === would get
 * them wrong in obvious ones. So the rules are spelled out here once.
 */
final class ValueComparator
{
    private function __construct()
    {
    }

    /** Nothing was entered: null, an empty text, or an empty list. 0 and false are values. */
    public static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    public static function equals(mixed $a, mixed $b): bool
    {
        $aEmpty = self::isEmpty($a);
        $bEmpty = self::isEmpty($b);

        if ($aEmpty || $bEmpty) {
            return $aEmpty && $bEmpty;
        }

        if (is_bool($a) || is_bool($b) || self::isBoolWord($a) || self::isBoolWord($b)) {
            $left = self::toBool($a);
            $right = self::toBool($b);

            return $left !== null && $right !== null && $left === $right;
        }

        if (self::isPlainNumber($a) && self::isPlainNumber($b)) {
            return abs((float) $a - (float) $b) < 1e-9;
        }

        if (is_scalar($a) && is_scalar($b)) {
            return (string) $a === (string) $b;
        }

        return $a == $b;
    }

    /**
     * A number, or a text that is nothing but a plain number. "007" and "1e3"
     * are NOT plain numbers: they are most likely codes, and comparing "007"
     * with "7" as numbers would call two different codes equal.
     */
    private static function isPlainNumber(mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            return true;
        }

        return is_string($value) && preg_match('/^-?(0|[1-9]\d*)(\.\d+)?$/D', $value) === 1;
    }

    /** The words "true"/"false" written in a condition mean a yes/no field, whatever way the stored value came back (1, "1", true). */
    private static function isBoolWord(mixed $value): bool
    {
        return is_string($value) && in_array(strtolower($value), ['true', 'false'], true);
    }

    private static function toBool(mixed $value): ?bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }
}
