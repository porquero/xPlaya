<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;

/**
 * Convierte lo que manda la grilla editable de registros hijos (texto de
 * cada celda) en los valores que espera el guardado: mismas conversiones que
 * el formulario del registro, solo para los campos que se pueden editar.
 */
final class RelatedGridPayload
{
    /**
     * @param array<string, mixed> $input campo => valor enviado
     * @param array<int, string> $allowed campos que quien guarda puede editar
     * @return array<string, mixed>
     */
    public static function fromInput(EntityMeta $meta, array $input, array $allowed): array
    {
        $data = [];
        foreach ($allowed as $name) {
            $field = $meta->fieldByLogicalName($name);
            if ($field === null || $field->visibility !== FieldVisibility::Standard || !array_key_exists($name, $input)) {
                continue;
            }

            $raw = $input[$name];
            if ($field->type === FieldType::Bool) {
                $data[$name] = $raw === true || $raw === 1 || $raw === '1' || $raw === 'true';
                continue;
            }
            if (is_array($raw)) {
                continue;
            }

            $raw = (string) ($raw ?? '');
            $data[$name] = match ($field->type) {
                FieldType::Int => $raw === '' ? null : (preg_match('/^\s*-?\d+\s*$/', $raw) === 1 ? (int) $raw : $raw),
                FieldType::Date => $raw === '' ? null : ($field->datePrecision === DatePrecision::MonthYear && preg_match('/^\d{4}-\d{2}$/', $raw) === 1 ? $raw . '-01' : $raw),
                default => $raw === '' ? null : $raw,
            };
        }

        return $data;
    }

    /**
     * Solo lo que de verdad cambió respecto del registro actual.
     *
     * @param array<string, mixed> $submitted
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    public static function onlyChanges(array $submitted, array $current): array
    {
        $changes = [];
        foreach ($submitted as $name => $value) {
            if (self::normalize($value) !== self::normalize($current[$name] ?? null)) {
                $changes[$name] = $value;
            }
        }

        return $changes;
    }

    private static function normalize(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_numeric($value) && str_contains((string) $value, '.')) {
            return rtrim(rtrim((string) $value, '0'), '.');
        }

        return (string) $value;
    }
}
