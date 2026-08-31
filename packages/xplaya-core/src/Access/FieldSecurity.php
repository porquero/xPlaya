<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Contract\FieldSecurityInterface;
use Xplaya\Core\Contract\PermissionGatewayInterface;
use Xplaya\Core\Domain\Entity\EntityRegistry;
use Xplaya\Core\Domain\Entity\FieldVisibility;

/**
 * Plain read/edit boolean per role and field, matching EspoCRM (docs/03
 * §2.4). $rolesWithAccessToThisRow MUST already be the row-scoped result of
 * ScopeResolverInterface::rolesWithAccessToRow() - this class has no way to
 * detect a caller passing the actor's full, unfiltered role list instead,
 * so that discipline lives entirely in DataAccess (docs/00's documented
 * leak risk).
 *
 * WHAT HAPPENS WHEN NOBODY SAID ANYTHING is decided by the field, not by
 * this class (see FieldVisibility, docs/08):
 *
 *   Standard  -> allowed unless every role with access to the row denies it
 *   Sensitive -> denied unless at least one of them grants it
 *
 * Both directions follow the same union rule the entity-level engine uses:
 * among the roles that reach this row, the more permissive one wins. That
 * is EspoCRM's documented behaviour for merging roles, and applying it here
 * too keeps one mental model for the whole permission system.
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

        $roleCount = count(array_unique($roleIds));
        $allowed = [];

        foreach ($definition->securableFields() as $field) {
            $declarations = $declared[$field->logicalName] ?? [];
            $granted = in_array(true, $declarations, true);

            $isAllowed = match ($field->visibility) {
                // Explicitly granted by someone, or simply not mentioned by
                // at least one role - that role's silence is a yes.
                FieldVisibility::Standard => $granted || count($declarations) < $roleCount,
                // Silence is a no. Somebody has to say yes.
                FieldVisibility::Sensitive => $granted,
                default => false,
            };

            if ($isAllowed) {
                $allowed[] = $field->logicalName;
            }
        }

        return $allowed;
    }
}
