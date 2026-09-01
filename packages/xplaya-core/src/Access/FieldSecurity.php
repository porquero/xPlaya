<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Contract\FieldSecurityInterface;
use Xplaya\Core\Contract\PermissionGatewayInterface;
use Xplaya\Core\Domain\Entity\EntityRegistry;

/**
 * Plain read/edit boolean per role and field, matching EspoCRM (docs/03
 * §2.4). $rolesWithAccessToThisRow MUST already be the row-scoped result of
 * ScopeResolverInterface::rolesWithAccessToRow() - this class has no way to
 * detect a caller passing the actor's full, unfiltered role list instead,
 * so that discipline lives entirely in DataAccess (docs/00's documented
 * leak risk).
 *
 * DEFAULT-DENY, WITHOUT EXCEPTIONS. A field is readable or editable only
 * because some role that reaches this row says so, in a row of
 * role_permission_field. Silence grants nothing - not for an ordinary
 * field, not for a new field, not for anyone. A user with no roles can
 * therefore read no field of any record, which is the intended answer and
 * not an edge case (docs/08).
 *
 * The engine applies the administrator's policy; it never supplies one on
 * their behalf. The cost of that is real - every field of every role has to
 * be stated - and it is accepted deliberately: an administrator who cannot
 * enumerate what a role can see does not know what a role can see.
 *
 * Among the roles that DO say something, the union rule of the rest of the
 * engine applies: the more permissive one wins, matching EspoCRM's
 * documented behaviour for merging roles.
 */
final class FieldSecurity implements FieldSecurityInterface
{
    public function __construct(
        private readonly PermissionGatewayInterface $gateway,
        private readonly EntityRegistry $entities,
    ) {
    }

    public function readableFields(array $rolesWithAccessToThisRow, string $entityType): array
    {
        return $this->fieldsWhere($rolesWithAccessToThisRow, $entityType, 'can_read');
    }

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

        $definition = $this->entities->get($entityType);

        // field => [role id => granted?]. Only roles that said something
        // about the field appear; silence is what the visibility resolves.
        $declared = [];
        foreach ($this->gateway->findRolePermissionFields($roleIds, $entityType) as $row) {
            $declared[$row['field']][$row['role_id']] = (bool) $row[$permission];
        }

        $allowed = [];

        foreach ($definition->securableFields() as $field) {
            // Explicitly granted by at least one role with access to the
            // row. No declaration, no access.
            if (in_array(true, $declared[$field->logicalName] ?? [], true)) {
                $allowed[] = $field->logicalName;
            }
        }

        return $allowed;
    }
}
