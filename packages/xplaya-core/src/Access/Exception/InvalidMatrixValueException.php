<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * The value of a matrix field is not a list of rows of the shape the field
 * declares. Thrown by RowMapper::toColumns(), so it flows through the same
 * catch as any other refused save.
 *
 * @api
 */
final class InvalidMatrixValueException extends FieldValueException
{
    public function __construct(string $field, private readonly string $reason)
    {
        parent::__construct($field, "El campo '{$field}': {$reason}");
    }

    public function messageFor(string $fieldLabel): string
    {
        return "El campo '{$fieldLabel}': {$this->reason}";
    }
}
