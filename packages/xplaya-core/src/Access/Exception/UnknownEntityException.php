<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * An entity name that does not exist in entity_type / has no EntityMeta
 * configured.
 */
final class UnknownEntityException extends AccessException
{
    public function __construct(string $entityType)
    {
        parent::__construct("Unknown entity: '{$entityType}'");
    }
}
