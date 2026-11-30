<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Cómo se compara el valor del campo de referencia con los valores de la
 * regla. Cada operador solo es válido para ciertos tipos de campo de
 * referencia: lo decide Admin\SchemaSynchronizer::setFieldDependencies().
 */
enum DependencyOperator: string
{
    case Equals = 'equals';
    case In = 'in';
    case NotIn = 'notIn';
    case Empty = 'empty';
    case NotEmpty = 'notEmpty';

    /** Los operadores de vacío no llevan valores; los demás necesitan al menos uno. */
    public function needsValues(): bool
    {
        return $this !== self::Empty && $this !== self::NotEmpty;
    }
}
