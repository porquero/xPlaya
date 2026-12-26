<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Contract\ActivityGatewayInterface;
use Xplaya\Core\Access\Contract\DataPrivacyInterface;
use Xplaya\Core\Access\Contract\DataPrivacyLogGatewayInterface;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\FieldSecurityInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\ScopeResolverInterface;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Exception\DataPrivacyNotAllowedException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\Permission\DataPrivacyAction;
use Xplaya\Core\Access\Permission\GlobalPermission;

/**
 * View and erase (anonymize) personal data. Deliberately its
 * own facade, not a mode of DataAccess, because it composes with the rest
 * of the ACL engine asymmetrically:
 *
 *  - viewPersonalData() answers a subject-access request. It is gated ONLY
 *    by the `dataPrivacy` global permission, and bypasses row-scope and
 *    field-read permission entirely - the point is to see personal data on
 *    ANY record, not just ones the actor could normally read (this axis
 *    deliberately does not compose with ordinary read access, unlike
 *    erase below).
 *  - anonymizePersonalData() additionally intersects with ordinary
 *    field-edit permission, per field: a field the actor cannot edit is
 *    SKIPPED, never anonymized, and this does not fail the whole
 *    operation. This mirrors EspoCRM's own documented behaviour ("it's
 *    possible to erase certain fields if the User has edit access") and is
 *    exactly why this cannot reuse DataAccess::update() - RowMapper's
 *    toColumns() is deliberately all-or-nothing (one disallowed field
 *    rejects the whole write), which is the wrong semantics here.
 *
 * Row-scope is bypassed the same way DataAccess::fetchRow() masks: by
 * passing a null QueryFragment to the gateway, which still respects
 * soft-delete but skips row-level ACL. Missing-row and no-permission both
 * surface as AccessDeniedException, matching DataAccess's own choice not
 * to let a caller distinguish "doesn't exist" from "no access" (ID
 * enumeration prevention).
 *
 * Every call is logged (audit who/when) via
 * DataPrivacyLogGatewayInterface - an insert-only table, because an
 * editable audit trail is not an audit trail.
 */
final class DataPrivacy implements DataPrivacyInterface
{
    public function __construct(
        private readonly EntityGatewayInterface $gateway,
        private readonly EntityMetaProviderInterface $entities,
        private readonly FieldSecurityInterface $fieldSecurity,
        private readonly ScopeResolverInterface $scopeResolver,
        private readonly GlobalPermissionResolver $globalPermissions,
        private readonly DataPrivacyLogGatewayInterface $log,
        private readonly IdGeneratorInterface $ids,
        private readonly ?ActivityGatewayInterface $activity = null,
    ) {
    }

    public function viewPersonalData(string $entityType, string $id, UserContext $actor): array
    {
        $this->requireDataPrivacyPermission($actor, $entityType, DataPrivacyAction::View);

        $meta = $this->entities->get($entityType);
        $row = $this->fetchRowIgnoringRowScope($meta, $id, $entityType);

        $payload = [];
        foreach ($meta->personalDataFields() as $field) {
            $payload[$field->logicalName] = $this->cast($field, $row[$field->column] ?? null);
        }

        $this->log->record(
            $this->ids->generate(),
            $entityType,
            $id,
            DataPrivacyAction::View,
            array_keys($payload),
            $actor->userId,
        );

        return $payload;
    }

    public function anonymizePersonalData(string $entityType, string $id, UserContext $actor): array
    {
        $this->requireDataPrivacyPermission($actor, $entityType, DataPrivacyAction::Anonymize);

        $meta = $this->entities->get($entityType);
        $this->fetchRowIgnoringRowScope($meta, $id, $entityType); // asserts existence

        $editPredicate = $this->scopeResolver->resolve($actor, $entityType, Action::Edit);
        $editableFields = $this->fieldSecurity->editableFields($editPredicate->contributingRoleIds, $entityType);

        $columns = [];
        $anonymized = [];
        $skipped = [];

        foreach ($meta->personalDataFields() as $field) {
            if (!in_array($field->logicalName, $editableFields, true)) {
                $skipped[] = $field->logicalName;
                continue;
            }

            $columns[$field->column] = $this->anonymizedValueFor($field, $id);
            $anonymized[] = $field->logicalName;
        }

        if ($columns !== []) {
            $this->gateway->update($meta->table, $id, $columns);
        }

        // Los comentarios del historial pueden nombrar a la persona: quedan
        // como letras X, con su autor y su fecha.
        $this->activity?->blankComments($entityType, $id);

        $this->log->record(
            $this->ids->generate(),
            $entityType,
            $id,
            DataPrivacyAction::Anonymize,
            $anonymized,
            $actor->userId,
        );

        return ['anonymized' => $anonymized, 'skipped' => $skipped];
    }

    private function requireDataPrivacyPermission(UserContext $actor, string $entityType, DataPrivacyAction $action): void
    {
        if (!$this->globalPermissions->grants($actor, GlobalPermission::DataPrivacy)) {
            throw new DataPrivacyNotAllowedException($entityType, $action->value);
        }
    }

    /** @return array<string, mixed> */
    private function fetchRowIgnoringRowScope(EntityMeta $meta, string $id, string $entityType): array
    {
        $row = $this->gateway->fetchRow($meta->table, $id, null);

        if ($row === null) {
            // Deliberately the same exception ordinary reads use for a
            // missing row - never let a caller learn "exists but I can't
            // see it" vs "doesn't exist" (the same ID-enumeration
            // rationale, unchanged here even though this path never
            // consults row-scope in the first place).
            throw new AccessDeniedException($entityType, Action::Read, $id);
        }

        return $row;
    }

    private function cast(FieldDefinition $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($field->type) {
            FieldType::Bool => (bool) $value,
            FieldType::Int => (int) $value,
            default => $value,
        };
    }

    /**
     * Type-appropriate placeholder for a NOT NULL field; nullable fields
     * simply go to null. The id is embedded in the string placeholder
     * specifically because xplaya_user.email carries a UNIQUE constraint -
     * a single fixed literal would collide the second time a user is
     * anonymized.
     */
    private function anonymizedValueFor(FieldDefinition $field, string $id): mixed
    {
        if ($field->nullable) {
            return null;
        }

        return match ($field->type) {
            FieldType::Int, FieldType::Decimal => 0,
            FieldType::Bool => false,
            FieldType::DateTime => '1970-01-01 00:00:00',
            // B045: agregados EXPLICITAMENTE en vez de dejarlos caer en el
            // `default` de abajo - a diferencia de un String/Text/Enum,
            // donde el placeholder generico "[Anonymized:id]" sigue siendo
            // un valor de columna valido, una columna DATE/TIME real
            // rechazaria ese texto de lleno (error de MySQL/MariaDB al
            // hacer el UPDATE) para cualquier campo Date/Time NOT NULL
            // marcado personal - el mismo tipo de "trampa silenciosa" que
            // este match, exhaustivo salvo por su propio default, no
            // detecta solo con agregar un FieldType nuevo.
            FieldType::Date => '1970-01-01',
            FieldType::Time => '00:00:00',
            FieldType::Matrix => null,
            FieldType::File, FieldType::Files => null,
            default => sprintf('[Anonymized:%s]', $id),
        };
    }
}
