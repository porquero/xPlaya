<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Permission;

/**
 * The values a role-level permission can take, matching EspoCRM's own
 * vocabulary: yes/no for the boolean ones, all/team/no for the scoped ones
 * (docs/09).
 *
 * "Not set" is deliberately NOT a case here: it is the absence of a row,
 * not a value. A role that says nothing contributes nothing to the merge,
 * which is different from a role that says No - and keeping the distinction
 * in the storage rather than in an enum case is what makes the merge honest
 * when a user holds several roles.
 */
enum GlobalPermissionValue: string
{
    case No = 'no';
    case Team = 'team';
    case All = 'all';
    case Yes = 'yes';

    /**
     * How permissive this value is, for merging across roles - the same
     * "more permissive wins" rule the rest of the engine uses. All and Yes
     * share a rank because a given permission only ever uses one of the two
     * families (see GlobalPermission::allowedValues()).
     */
    public function rank(): int
    {
        return match ($this) {
            self::No => 0,
            self::Team => 1,
            self::All, self::Yes => 2,
        };
    }

    public function grantsSomething(): bool
    {
        return $this !== self::No;
    }
}
