<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * The actor tried to assign a record to another user beyond what their
 * role-level Assignment permission allows. Distinct from
 * FieldNotAllowedException on purpose: being unable to touch assignedUserId
 * at all and being unable to point it at THAT user are different failures,
 * and an administrator debugging a role needs to know which one happened.
 *
 * @api
 */
final class AssignmentNotAllowedException extends AccessException
{
    public function __construct(string $targetUserId)
    {
        parent::__construct("Cannot assign records to user #{$targetUserId}");
    }
}
