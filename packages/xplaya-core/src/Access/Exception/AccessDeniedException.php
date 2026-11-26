<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\Query\ScopePredicate;

/**
 * None of the actor's roles grant access to the entity/action/row in
 * question (ScopePredicate::$noAccess === true).
 *
 * @api
 */
final class AccessDeniedException extends AccessException
{
    public function __construct(string $entityType, Action $action, ?string $id = null)
    {
        $subject = $id !== null ? "{$entityType}#{$id}" : $entityType;
        parent::__construct("Access denied: {$action->value} on {$subject}");
    }
}
