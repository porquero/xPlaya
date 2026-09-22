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
     * B036: un campo $computed (Access\Meta\FieldDefinition::$computed) se
     * saca de la lista de editables SIEMPRE, sin importar rol ni
     * role_permission_field - su valor lo pone la formula de la entidad
     * (Infrastructure\Formula\SymfonyFormulaEvaluator vía
     * DataAccess::applyComputedFields()), nunca el usuario. Se filtra ACA y
     * no en fieldsWhere() a proposito: readableFields() comparte ese mismo
     * helper y un campo calculado tiene que seguir siendo legible
     * normalmente, solo no editable.
     */
    public function editableFields(array $rolesWithAccessToThisRow, string $entityType): array
    {
        $allowed = $this->fieldsWhere($rolesWithAccessToThisRow, $entityType, 'can_edit');

        if ($allowed === []) {
            return $allowed;
        }

        $meta = $this->entities->get($entityType);

        return array_values(array_filter(
            $allowed,
            static fn (string $logicalName): bool => $meta->fieldByLogicalName($logicalName)?->computed !== true,
        ));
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
