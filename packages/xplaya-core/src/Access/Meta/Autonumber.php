<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * How the text of a FieldFormat::Autonumber field is built from its settings:
 * a fixed prefix followed by the sequence number padded with zeros to a
 * minimum width. A number wider than the padding is written whole, never cut.
 *
 * @api
 */
final class Autonumber
{
    public const MAX_PREFIX_LENGTH = 20;

    public const MAX_PAD_LENGTH = 15;

    public const DEFAULT_PAD_LENGTH = 6;

    public static function format(string $prefix, int $padLength, int $number): string
    {
        return $prefix . str_pad((string) $number, max(0, $padLength), '0', STR_PAD_LEFT);
    }

    /** Letters, digits and - _ . / only: the prefix ends up in a code people read and search. */
    public static function isValidPrefix(string $prefix): bool
    {
        return mb_strlen($prefix) <= self::MAX_PREFIX_LENGTH && preg_match('/^[A-Za-z0-9_.\/-]*$/', $prefix) === 1;
    }
}
