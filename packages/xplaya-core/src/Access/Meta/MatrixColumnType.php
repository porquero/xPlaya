<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * What a column of a matrix field holds. Deliberately few: a matrix row is a
 * small structured record, not a table of its own.
 *
 * @api
 */
enum MatrixColumnType: string
{
    case Text = 'text';
    case Number = 'number';
    case Bool = 'bool';

    /** The word an administrator writes for this type: the same in every language. */
    public function keyword(): string
    {
        return match ($this) {
            self::Text => 'text',
            self::Number => 'number',
            self::Bool => 'boolean',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Text => 'Texto',
            self::Number => 'Número',
            self::Bool => 'Sí/No',
        };
    }
}
