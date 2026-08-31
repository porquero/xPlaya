<?php

declare(strict_types=1);

namespace Xplaya\Core\Contract;

/**
 * See docs/03-data-access-layer.md. $rolesWithAccessToThisRow must come
 * from ScopeResolverInterface::rolesWithAccessToRow() for the specific row
 * in question - passing the actor's full, unfiltered role list here
 * reintroduces the leak described in docs/00.
 *
 * Field security is a plain read/edit boolean per role, matching EspoCRM
 * exactly (confirmed against docs.espocrm.com/administration/
 * roles-management) - there is no own/team/all scoping at the field level,
 * only at the entity/action level resolved by ScopeResolverInterface.
 */
interface FieldSecurityInterface
{
    /**
     * @param array<int, string> $rolesWithAccessToThisRow
     * @return array<int, string>
     */
    public function readableFields(array $rolesWithAccessToThisRow, string $entityType): array;

    /**
     * @param array<int, string> $rolesWithAccessToThisRow
     * @return array<int, string>
     */
    public function editableFields(array $rolesWithAccessToThisRow, string $entityType): array;
}
