<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * A create/update was attempted with a field outside editableFields() for
 * every role the actor has with access to the row. The whole operation is
 * rejected - the field is never silently dropped. See docs/03.
 */
final class FieldNotAllowedException extends AccessException
{
    public function __construct(string $entityType, string $field)
    {
        parent::__construct("Field '{$field}' is not editable by the actor on '{$entityType}'");
    }
}
