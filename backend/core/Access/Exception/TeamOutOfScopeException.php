<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * create/edit with access level 'team' trying to assign the record to a
 * team the actor does not belong to. See docs/00 on what 'team' means for
 * the create action.
 */
final class TeamOutOfScopeException extends AccessException
{
    public function __construct(string $teamId)
    {
        parent::__construct("Team #{$teamId} is out of the actor's scope");
    }
}
