<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Meta\EntityMeta;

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
    public static function of(EntityMeta $meta): array
    {
        return array_map(static fn ($rule): array => $rule->toStoredArray(), $meta->fieldDependencies);
    }
}
