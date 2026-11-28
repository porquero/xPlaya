<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;

/**
 * The text that stands for a record wherever it is shown as the target of a
 * relation (picker, selected value, detail). It is the first list column that
 * has a value, preferring plain text over codes: a record whose first column
 * happens to be empty shows its next filled column instead of its raw id.
 * The id is only the last resort.
 */
final class RecordLabel
{
    /** @param array<string, mixed> $row */
    public static function of(EntityMeta $meta, array $row, string $fallback): string
    {
        $codes = null;

        foreach ($meta->layout->listFields as $name) {
            $value = $row[$name] ?? null;
            if ($value === null || $value === '' || is_array($value)) {
                continue;
            }

            $type = $meta->fieldByLogicalName($name)?->type;
            if ($type === FieldType::Id || $type === FieldType::Enum) {
                $codes ??= (string) $value;
                continue;
            }

            return is_bool($value) ? ($value ? 'Sí' : 'No') : (string) $value;
        }

        return $codes ?? $fallback;
    }
}
