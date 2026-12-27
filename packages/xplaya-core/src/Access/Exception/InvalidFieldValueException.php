<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * A value that does not fit the field's type or size (text in a number, a
 * date that does not exist). Rejected before, or instead of, the database
 * error.
 *
 * @api
 */
final class InvalidFieldValueException extends FieldValueException
{
    public function __construct(string $field, private readonly string $problem)
    {
        parent::__construct($field, "El campo '{$field}' {$problem}");
    }

    /** The same problem reported on another name (storage only knows columns). */
    public function onField(string $field, string $entityType): self
    {
        $copy = new self($field, $this->problem);
        $copy->entityType = $entityType;

        return $copy;
    }

    public function messageFor(string $fieldLabel): string
    {
        return "El campo '{$fieldLabel}' {$this->problem}";
    }
}
