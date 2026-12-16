<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Selection;

use Xplaya\Core\Access\Meta\FieldType;

/** How one condition of a selection rule compares a field with its values. */
enum SelectionOperator: string
{
    case Equals = 'equals';
    case NotEquals = 'notEquals';
    case In = 'in';
    case NotIn = 'notIn';
    case Empty = 'empty';
    case NotEmpty = 'notEmpty';
    case GreaterThan = 'greaterThan';
    case LessThan = 'lessThan';

    public function needsValues(): bool
    {
        return $this !== self::Empty && $this !== self::NotEmpty;
    }

    /** @return list<self> */
    public static function allowedFor(FieldType $type): array
    {
        return match ($type) {
            FieldType::Bool => [self::Equals],
            FieldType::Int, FieldType::Decimal, FieldType::Date, FieldType::DateTime, FieldType::Time => [
                self::Equals, self::NotEquals, self::GreaterThan, self::LessThan, self::Empty, self::NotEmpty,
            ],
            FieldType::Enum, FieldType::String, FieldType::Id => [
                self::Equals, self::NotEquals, self::In, self::NotIn, self::Empty, self::NotEmpty,
            ],
            default => [],
        };
    }
}
