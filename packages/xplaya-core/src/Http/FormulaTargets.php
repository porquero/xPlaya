<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

/**
 * Nombres de los campos que escribe el script de fórmula de una entidad
 * (una línea "campo: expresión" por campo), para avisar en administración
 * que un campo de solo lectura lo llena esa fórmula.
 */
final class FormulaTargets
{
    /** @return array<int, string> */
    public static function of(?string $script): array
    {
        if ($script === null || trim($script) === '') {
            return [];
        }

        preg_match_all('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*:/m', $script, $matches);

        return array_values(array_unique($matches[1]));
    }
}
