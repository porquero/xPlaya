<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Entity;

/**
 * Storage/serialization shape of a field, independent of both the SQL
 * column type and any future frontend widget. Kept intentionally small -
 * this is metadata for the access layer and API payloads, not a full type
 * system.
 */
enum FieldType: string
{
    case Id = 'id';
    case String = 'string';
    case Text = 'text';
    case Int = 'int';
    case Decimal = 'decimal';
    case Bool = 'bool';
    case DateTime = 'datetime';
    case Enum = 'enum';
}
