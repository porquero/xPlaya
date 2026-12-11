<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDependency;
use Xplaya\Core\Access\Meta\FieldType;

/**
 * Las dependencias de una entidad en la forma que el formulario necesita
 * para mostrar y ocultar campos al vuelo. El navegador solo ayuda: el
 * servidor vuelve a evaluar las mismas reglas al guardar.
 */
final class FormDependencyRules
{
    private function __construct()
    {
    }

    /** @return array<int, array{targetField: string, effect: string, controllerField: string, operator: string, values: array<int, string>}> */
    public static function of(EntityMeta $meta, string $recordState = FieldDependency::STATE_SAVED): array
    {
        // Las reglas que apuntan a una relación (registros relacionados) no
        // son del formulario: el detalle las aplica y el servidor las exige.
        $fieldRules = array_filter(
            $meta->fieldDependencies,
            static fn ($rule): bool => $meta->fieldByLogicalName($rule->targetField) !== null,
        );

        return array_values(array_map(static function ($rule) use ($recordState): array {
            $stored = $rule->toStoredArray();
            if ($rule->controllerField === FieldDependency::RECORD_STATE) {
                $stored['state'] = $recordState;
            }

            return $stored;
        }, $fieldRules));
    }

    /**
     * Los valores de una condición tal como los ve la persona: "Sí"/"No"
     * para un campo Sí/No, la etiqueta de cada opción de una lista, y la
     * etiqueta del registro cuando la lista viene de otra entidad
     * ($sourceLabel recibe entidad e id y devuelve null si no la resuelve).
     * Lo que no se pueda traducir queda como llegó.
     *
     * @param array<int, string> $values
     * @param \Closure(string, string): ?string $sourceLabel
     * @return array<int, string>
     */
    public static function valueLabels(EntityMeta $meta, string $controllerField, array $values, \Closure $sourceLabel): array
    {
        if ($controllerField === FieldDependency::RECORD_STATE) {
            return array_map(static fn (string $v): string => $v === FieldDependency::STATE_NEW ? 'recién creado' : 'ya guardado', $values);
        }

        $field = $meta->fieldByLogicalName($controllerField);
        if ($field === null) {
            return $values;
        }

        return array_map(static function (string $value) use ($field, $sourceLabel): string {
            if ($field->type === FieldType::Bool) {
                return $value === '1' ? 'Sí' : ($value === '0' ? 'No' : $value);
            }

            foreach ($field->enumOptions as $option) {
                if ($option->value === $value) {
                    return $option->label;
                }
            }

            if ($field->enumSourceEntity !== null) {
                return $sourceLabel($field->enumSourceEntity, $value) ?? $value;
            }

            return $value;
        }, $values);
    }
}
