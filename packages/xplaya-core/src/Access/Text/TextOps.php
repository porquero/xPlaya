<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Text;

/**
 * Pure text operations shared by the formula functions and the print
 * template filters, so both behave exactly the same. An empty or null input,
 * or an invalid number, always gives '' - an optional field with no value is
 * the normal state of a new record and neither a formula nor a printout must
 * blow up over it. Results are capped at MAX_RESULT_LENGTH characters.
 */
final class TextOps
{
    /** Longest text these operations return; a badly written template cannot grow memory without limit. */
    public const MAX_RESULT_LENGTH = 10000;

    private const ACCENTS = [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ã' => 'A', 'Å' => 'A',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Ö' => 'O', 'Õ' => 'O',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
        'ñ' => 'n', 'Ñ' => 'N', 'ç' => 'c', 'Ç' => 'C', 'ß' => 'ss',
    ];

    private static ?\Closure $transliterator = null;

    public static function left(mixed $text, mixed $n): string
    {
        $text = self::text($text);
        $n = self::count($n);

        return $text === '' || $n === null ? '' : mb_substr($text, 0, min($n, self::MAX_RESULT_LENGTH));
    }

    public static function right(mixed $text, mixed $n): string
    {
        $text = self::text($text);
        $n = self::count($n);
        if ($text === '' || $n === null || $n === 0) {
            return '';
        }

        return mb_substr($text, -min($n, self::MAX_RESULT_LENGTH));
    }

    public static function substr(mixed $text, mixed $start, mixed $length): string
    {
        $text = self::text($text);
        $start = self::count($start);
        $length = self::count($length);

        return $text === '' || $start === null || $length === null
            ? ''
            : mb_substr($text, $start, min($length, self::MAX_RESULT_LENGTH));
    }

    public static function word(mixed $text, mixed $n): string
    {
        $text = self::text($text);
        $n = self::count($n);
        if ($text === '' || $n === null || $n < 1) {
            return '';
        }
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? '' : ($words[$n - 1] ?? '');
    }

    public static function len(mixed $text): int
    {
        return mb_strlen(self::text($text));
    }

    public static function replace(mixed $text, mixed $search, mixed $replacement): string
    {
        $text = self::text($text);
        $search = self::text($search);
        if ($text === '' || $search === '') {
            return $text;
        }
        $result = str_replace($search, self::text($replacement), $text);

        return mb_strlen($result) > self::MAX_RESULT_LENGTH ? mb_substr($result, 0, self::MAX_RESULT_LENGTH) : $result;
    }

    public static function alnum(mixed $text): string
    {
        $text = self::text($text);
        if ($text === '') {
            return '';
        }

        return preg_replace('/[^A-Za-z0-9]+/', '', self::ascii($text)) ?? '';
    }

    /** The text without accents ("Camión" -> "Camion"); other characters are kept. */
    public static function ascii(mixed $text): string
    {
        $text = self::text($text);
        if ($text === '') {
            return '';
        }
        // The letters of Spanish, Portuguese, French and German are mapped by
        // hand: iconv on some systems writes "Cami'on" for "Camión".
        $text = strtr($text, self::ACCENTS);

        self::$transliterator ??= self::transliterator();

        return (self::$transliterator)($text);
    }

    public static function upper(mixed $text): string
    {
        return mb_strtoupper(self::text($text));
    }

    public static function lower(mixed $text): string
    {
        return mb_strtolower(self::text($text));
    }

    /** Every word starting with a capital: "juan perez" -> "Juan Perez". */
    public static function title(mixed $text): string
    {
        return mb_convert_case(self::text($text), MB_CASE_TITLE);
    }

    /** Only the first letter in capitals; the rest is left as it is. */
    public static function capitalize(mixed $text): string
    {
        $text = self::text($text);

        return $text === '' ? '' : mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    public static function trim(mixed $text): string
    {
        return trim(self::text($text));
    }

    /** At most $n characters; when it cuts, $suffix goes after them. */
    public static function truncate(mixed $text, mixed $n, mixed $suffix = '…'): string
    {
        $text = self::text($text);
        $n = self::count($n);
        if ($text === '' || $n === null) {
            return '';
        }
        $n = min($n, self::MAX_RESULT_LENGTH);

        return mb_strlen($text) <= $n ? $text : mb_substr($text, 0, $n) . self::text($suffix);
    }

    public static function text(mixed $value): string
    {
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /** A non-negative whole number, or null when the argument is anything else. */
    public static function count(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_float($value) && $value >= 0 && $value === floor($value)) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Accent stripper for alnum(). Fails when the server has neither the intl
     * transliterator nor iconv: returning text that still has accents would
     * silently produce wrong codes.
     *
     * @return \Closure(string): string
     */
    private static function transliterator(): \Closure
    {
        if (function_exists('transliterator_transliterate')) {
            return static fn (string $text): string => transliterator_transliterate('Any-Latin; Latin-ASCII', $text) ?: '';
        }
        if (function_exists('iconv')) {
            return static fn (string $text): string => (string) @iconv('UTF-8', 'ASCII//TRANSLIT', $text);
        }

        throw new \RuntimeException('Removing accents needs the PHP intl extension or iconv; enable one of them on this server.');
    }
}
