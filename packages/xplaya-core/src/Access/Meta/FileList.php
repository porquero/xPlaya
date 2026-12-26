<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * The value of a multiple-files field: the ids of its files, in the order they
 * were added, kept in one text column separated by commas (ids never contain
 * one).
 */
final class FileList
{
    /** How many files one field of one record may hold. */
    public const MAX_FILES = 20;

    /** @return list<string> without blanks or repeats; a lone id (a single-file value) is a list of one */
    public static function parse(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $id) {
            $id = is_scalar($id) ? trim((string) $id) : '';
            if ($id !== '' && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @param list<string> $ids */
    public static function encode(array $ids): ?string
    {
        return $ids === [] ? null : implode(',', $ids);
    }
}
