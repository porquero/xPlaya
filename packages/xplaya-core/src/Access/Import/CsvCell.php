<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Import;

/**
 * A spreadsheet runs a cell that starts with =, +, - or @ as a formula, so a
 * value typed by anyone could run in the spreadsheet of whoever opens an
 * export. Such a cell is written with a leading apostrophe, which importing
 * removes again. Numbers and phone numbers are left as they are.
 */
final class CsvCell
{
    public static function neutralize(string $value): string
    {
        return self::runsAsFormula($value) ? "'" . $value : $value;
    }

    public static function restore(string $value): string
    {
        return str_starts_with($value, "'") && self::runsAsFormula(substr($value, 1)) ? substr($value, 1) : $value;
    }

    private static function runsAsFormula(string $value): bool
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1
            && preg_match('/^[+\-][\d ().,$%\-]*$/', $value) !== 1;
    }
}
