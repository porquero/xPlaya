<?php

declare(strict_types=1);

namespace Xplaya\Core\Security;

use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\SystemRecords;
use Xplaya\Core\Access\UserContext;

/**
 * The "Sistema" actor: user 'user-system' with role 'role-system', both seeded
 * by database/schema.sql.
 *
 * It is built from constants and never reads the database, so asking for it
 * costs nothing. If the seeded rows are missing or the role was stripped of
 * its permissions, the actor is still returned and DataAccess denies what the
 * role does not grant: it fails closed, it does not silently widen.
 *
 * The user has no password and no API token, so nobody can sign in as it: it
 * exists only to be the author of what automations write, which is why audit
 * columns show "Sistema" instead of a person.
 */
final class SystemActorProvider implements SystemActorProviderInterface
{
    public const USER_ID = SystemRecords::USER_ID;
    public const ROLE_ID = SystemRecords::ROLE_ID;

    public function actor(): UserContext
    {
        return new UserContext(self::USER_ID, [self::ROLE_ID], [], UserType::Service);
    }
}
