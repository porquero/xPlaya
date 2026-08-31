<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Contract\FieldSecurityInterface;
use Xplaya\Core\Contract\PermissionGatewayInterface;
use Xplaya\Core\Domain\Entity\EntityRegistry;

/**
 * Plain read/edit boolean per role and field, matching EspoCRM (see
 * docs/03 §2.4). $rolesWithAccessToThisRow MUST already be the row-scoped
 * result of ScopeResolverInterface::rolesWithAccessToRow() - this class
 * has no way to detect a caller passing the actor's full, unfiltered role
 * list instead, so that discipline lives entirely in DataAccess (docs/00's
 * documented leak risk).
 *
 * Default-deny: a field with no matching role_permission_field row among
 * $rolesWithAccessToThisRow is absent from the result, never present with
 * a null/false value.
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
        return $this->fieldsWhere($rolesWithAccessToThisRow, $entityType, static fn (array $row) => $row['can_read']);
    }

    public function editableFields(array $rolesWithAccessToThisRow, string $entityType): array
    {
        return $this->fieldsWhere($rolesWithAccessToThisRow, $entityType, static fn (array $row) => $row['can_edit']);
    }

    /**
     * @param array<int, string> $roleIds
     * @return array<int, string>
     */
    private function fieldsWhere(array $roleIds, string $entityType, callable $predicate): array
    {
        if ($roleIds === []) {
            return [];
        }

        // Only securable (Standard-visibility) fields are ever governed by
        // role_permission_field - System/Internal fields are DataAccess's
        // own responsibility (always included / never included), see docs/04.
        $securable = array_flip($this->entities->get($entityType)->securableFieldNames());

        $allowed = [];
        foreach ($this->gateway->findRolePermissionFields($roleIds, $entityType) as $row) {
            if (!isset($securable[$row['field']])) {
                continue; // defensive: a stray row for a field the entity no longer declares
            }
            if ($predicate($row)) {
                $allowed[$row['field']] = true;
            }
        }

        return array_keys($allowed);
    }
}
