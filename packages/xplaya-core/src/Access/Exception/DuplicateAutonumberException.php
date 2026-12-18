<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * An autonumber value that arrived with the record (an import, the API) is
 * already in use by another one. The numbering never repeats, so the record is
 * rejected instead of saved.
 *
 * @api
 */
final class DuplicateAutonumberException extends FieldValueException
{
    public function __construct(string $field, private readonly string $value)
    {
        parent::__construct($field, "El valor '{$value}' del campo '{$field}' ya está en uso.");
    }

    public function messageFor(string $fieldLabel): string
    {
        return "El valor '{$this->value}' del campo '{$fieldLabel}' ya está en uso.";
    }
}
