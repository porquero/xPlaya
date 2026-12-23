<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;

/** Which fields can receive channel data, and how a received text fits one. */
final class LeadFields
{
    private const MAX_STRING = 255;
    private const MAX_TEXT = 16000;

    public static function accepts(FieldDefinition $field): bool
    {
        return $field->visibility === FieldVisibility::Standard
            && !$field->readOnly
            && $field->format !== FieldFormat::Autonumber
            && $field->enumSourceEntity === null
            && in_array($field->type, [FieldType::String, FieldType::Text, FieldType::Enum], true);
    }

    /** @return array<string, FieldDefinition> by logical name */
    public static function of(EntityMeta $meta): array
    {
        $fields = [];
        foreach ($meta->fields as $field) {
            if (self::accepts($field)) {
                $fields[$field->logicalName] = $field;
            }
        }

        return $fields;
    }

    /**
     * The text as that field can store it, or null if it does not fit: saving
     * the rest of the record matters more than one bad answer, and the answer
     * is still in the detail.
     */
    public static function fit(FieldDefinition $field, string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if ($field->type === FieldType::Enum && $field->enumOptions !== []) {
            $wanted = mb_strtolower($value);
            foreach ($field->enumOptions as $option) {
                if (mb_strtolower($option->value) === $wanted || mb_strtolower($option->label) === $wanted) {
                    return $option->value;
                }
            }

            return null;
        }
        $value = mb_substr($value, 0, $field->type === FieldType::Text ? self::MAX_TEXT : self::MAX_STRING);
        if ($field->format === FieldFormat::Email && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        if ($field->format === FieldFormat::Phone && preg_match('/^\+?[\d\s().-]{6,}$/', $value) !== 1) {
            return null;
        }
        if ($field->validationPattern !== null && @preg_match('#' . str_replace('#', '\#', $field->validationPattern) . '#u', $value) !== 1) {
            return null;
        }

        return $value;
    }
}
