<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Contract\PermissionGatewayInterface;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Permission\GlobalPermissionValue;

/**
 * Resolves the role-level permissions of an actor.
 *
 * Two rules, and they are the same two that govern the rest of the engine:
 *
 *   - NOT SET GRANTS NOTHING. A role that declares nothing about a
 *     permission contributes nothing. If no role of the actor declares it,
 *     the answer is No. Unlike a field - which inherits from its entity -
 *     there is nothing enclosing a role-level permission to fall back to.
 *   - ROLES MERGE PERMISSIVELY. Among the roles that DID declare it, the
 *     most permissive value wins, matching EspoCRM's documented behaviour
 *     for merging roles.
 *
 * Note the asymmetry that follows, and that is worth knowing when
 * configuring: a role that explicitly says No does not veto another role
 * that says All. To take a permission away from a user you remove it from
 * every role they hold, or you stop giving them the role that grants it.
 */
final class GlobalPermissionResolver
{
    public function __construct(private readonly PermissionGatewayInterface $gateway)
    {
    }

    public function resolve(UserContext $actor, GlobalPermission $permission): GlobalPermissionValue
    {
        $effective = GlobalPermissionValue::No;

        // The platform administrator holds every permission at its widest
        // value, with no role needed.
        if ($actor->isPlatformAdmin) {
            foreach ($permission->allowedValues() as $value) {
                if ($value->rank() > $effective->rank()) {
                    $effective = $value;
                }
            }

            return $effective;
        }

        foreach ($this->gateway->findGlobalPermissions($actor->roleIds) as $row) {
            if ($row['permission'] !== $permission->value) {
                continue;
            }

            $value = GlobalPermissionValue::tryFrom($row['value']);

            if ($value === null || !in_array($value, $permission->allowedValues(), true)) {
                throw new \LogicException(sprintf(
                    'Role "%s" stores "%s" for the "%s" permission, which only accepts: %s.',
                    $row['role_id'],
                    $row['value'],
                    $permission->value,
                    implode(', ', array_map(
                        static fn (GlobalPermissionValue $v) => $v->value,
                        $permission->allowedValues(),
                    )),
                ));
            }

            if ($value->rank() > $effective->rank()) {
                $effective = $value;
            }
        }

        return $effective;
    }

    public function grants(UserContext $actor, GlobalPermission $permission): bool
    {
        return $this->resolve($actor, $permission)->grantsSomething();
    }
}
