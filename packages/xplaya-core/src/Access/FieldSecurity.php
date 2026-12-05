<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\FieldSecurityInterface;
use Xplaya\Core\Access\Contract\PermissionGatewayInterface;
use Xplaya\Core\Access\Contract\ScopeResolverInterface;

/**
 * Plain read/edit boolean per role and field, matching EspoCRM.
 * $rolesWithAccessToThisRow MUST already be the row-scoped result of
 * ScopeResolverInterface::rolesWithAccessToRow() - this class has no way to
 * detect a caller passing the actor's full, unfiltered role list instead,
 * so that discipline lives entirely in DataAccess (a documented leak risk
 * otherwise).
 *
 * FIELDS ARE INHERITED FROM THE ENTITY PERMISSION; role_permission_field
 * states the EXCEPTIONS.
 *
 * A role that was granted an action on an entity thereby reaches that
 * entity's fields for that action. The administrator narrows specific
 * fields by declaring a row that says otherwise - which is why a field
 * added to an entity later is immediately usable by the roles that already
 * had the entity, and why taking one away is a deliberate, visible act.
 *
 * This does NOT weaken the rule that permission is explicit: the explicit
 * grant is the ENTITY permission the administrator gave the role. A user
 * with no roles reaches nothing, and a role with no permission on an
 * entity reaches none of its fields no matter what rows exist here -
 * DataAccess resolves the entity/action gate before ever asking this class.
 *
 * Union across roles, as everywhere else in the engine: the more permissive
 * one wins. So a role that stays silent about a field grants it (by
 * inheritance) even if another role the actor holds restricts it. That is
 * EspoCRM's documented behaviour for merging roles, and the reason a
 * restriction has to be declared on every role that must not see the field.
 */
final class FieldSecurity implements FieldSecurityInterface
{
    public function __construct(
        private readonly PermissionGatewayInterface $gateway,
        private readonly EntityMetaProviderInterface $entities,
    ) {
    }

    public function readableFields(array $rolesWithAccessToThisRow, string $entityType): array
    {
        return $this->fieldsWhere($rolesWithAccessToThisRow, $entityType, 'can_read');
    }

    /**
     * Campos editables según el ACL de campos. La marca "solo lectura" de un
     * campo la aplica DataAccess (el actor Sistema queda exento), no esta clase.
     *
     * @param array<int, string> $rolesWithAccessToThisRow
     * @return array<int, string>
     */
    public function editableFields(array $rolesWithAccessToThisRow, string $entityType): array
    {
        return $this->fieldsWhere($rolesWithAccessToThisRow, $entityType, 'can_edit');
    }

    /**
     * @param array<int, string> $roleIds
     * @return array<int, string>
     */
    private function fieldsWhere(array $roleIds, string $entityType, string $permission): array
    {
        if ($roleIds === []) {
            return [];
        }

        $meta = $this->entities->get($entityType);

        // The platform administrator is not bound by per-role field exceptions.
        // Fixed business rules (read-only fields, internal fields) are applied
        // elsewhere and stay in force.
        if (in_array(UserContext::PLATFORM_ADMIN_ROLE, $roleIds, true)) {
            return array_map(static fn ($f) => $f->logicalName, $meta->securableFields());
        }

        // field => [role id => granted?]. Only the roles that declared an
        // exception for the field appear here; the rest inherit.
        $declared = [];
        foreach ($this->gateway->findRolePermissionFields($roleIds, $entityType) as $row) {
            $declared[$row['field']][$row['role_id']] = (bool) $row[$permission];
        }

        $roleCount = count(array_unique($roleIds));
        $allowed = [];

        foreach ($meta->securableFields() as $field) {
            $exceptions = $declared[$field->logicalName] ?? [];

            // Granted if some role allows it outright, or if some role said
            // nothing about it - that role's entity permission carries the
            // field along, which is the inheritance.
            if (in_array(true, $exceptions, true) || count($exceptions) < $roleCount) {
                $allowed[] = $field->logicalName;
            }
        }

        return $allowed;
    }
}
