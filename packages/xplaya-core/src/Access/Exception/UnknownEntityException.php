<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * @api
 */
final class UnknownEntityException extends AccessException
{
    public function __construct(string $entityType)
    {
        parent::__construct("Unknown entity: '{$entityType}'");
    }
}
