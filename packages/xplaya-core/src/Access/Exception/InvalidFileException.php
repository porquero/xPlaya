<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * A file field was given something it cannot take: a file that is too big or
 * of a type that is not allowed, or an id that is not a file this person
 * uploaded for that field.
 *
 * @api
 */
final class InvalidFileException extends FieldValueException
{
    public function __construct(string $field, private readonly string $reason)
    {
        parent::__construct($field, $this->build($field));
    }

    public function messageFor(string $fieldLabel): string
    {
        return $this->build($fieldLabel);
    }

    private function build(string $name): string
    {
        return sprintf('%s: %s', $name, $this->reason);
    }
}
