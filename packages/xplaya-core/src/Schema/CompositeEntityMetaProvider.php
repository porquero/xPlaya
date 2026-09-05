<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema;

use Xplaya\Core\Access\Contract\EntityFormulaGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\Layout;

/**
 * Combines the two origins docs/10 §5 resolved the bootstrapping cycle
 * with: EntityRegistry (code - User, Team, Role, Account, Contact, Task,
 * and always the system entities) and DbEntityMetaProvider
 * (entity_definition rows - business entities created via
 * Admin\SchemaSynchronizer). This is now what EntityMetaProviderInterface
 * resolves to; the engine (ScopeResolver, FieldSecurity, DataAccess) still
 * only ever sees the interface, so neither origin - nor this merge - is
 * something it can notice (docs/04 §1).
 *
 * A name claimed by BOTH sources used to be an unconditional LogicException
 * (still the reflex for a real accident: two sources should never silently
 * pick a winner). docs/18 adds one deliberate exception: an administrator
 * can open a code-defined entity up for customization
 * (Admin\SchemaSynchronizer::enableCustomization()), which gives it a row
 * here too - on purpose, not by accident. createEntity() itself refuses to
 * create a new entity under a name EntityRegistry already claims (docs/18),
 * so by the time all() runs, a collision can ONLY mean that deliberate case
 * - it merges the extra fields onto the code EntityMeta instead of throwing.
 */
final class CompositeEntityMetaProvider implements EntityMetaProviderInterface
{
    /** @var array<string, EntityMeta>|null */
    private ?array $metaByName = null;

    public function __construct(
        private readonly EntityRegistry $codeDefinitions,
        private readonly DbEntityMetaProvider $dbDefinitions,
        private readonly EntityFormulaGatewayInterface $entityFormulas,
    ) {
    }

    public function get(string $entityType): EntityMeta
    {
        return $this->all()[$entityType] ?? throw new UnknownEntityException($entityType);
    }

    public function has(string $entityType): bool
    {
        return isset($this->all()[$entityType]);
    }

    /** @return array<string, EntityMeta> */
    public function all(): array
    {
        if ($this->metaByName !== null) {
            return $this->metaByName;
        }

        $metaByName = $this->codeDefinitions->all();

        foreach ($this->dbDefinitions->all() as $name => $meta) {
            if (isset($metaByName[$name])) {
                // docs/18: a customization row, never a genuine accident -
                // createEntity() already refuses this name (see class
                // docblock). $meta itself (a full, independently-synthesized
                // EntityMeta) is discarded here on purpose - only the extra
                // fields the customization row actually added matter; the
                // code entity already has its own system fields.
                $metaByName[$name] = $this->withExtraFields($metaByName[$name], $name);

                continue;
            }

            $metaByName[$name] = $meta;
        }

        // Campos calculados (docs/19): un solo SELECT para TODAS las
        // entidades, nunca uno por entidad - xplaya_entity_formula es
        // independiente de xplaya_entity_definition, así que esto aplica
        // por igual a una entidad de código nunca personalizada, una
        // personalizada (docs/18), y una creada desde cero.
        $formulasByName = $this->entityFormulas->findAll();
        foreach ($formulasByName as $name => $formulas) {
            if (isset($metaByName[$name])) {
                $metaByName[$name] = $this->withFormulas($metaByName[$name], $formulas);
            }
        }

        return $this->metaByName = $metaByName;
    }

    private function withExtraFields(EntityMeta $meta, string $name): EntityMeta
    {
        $extraFields = $this->dbDefinitions->findExtraFieldsFor($name);
        if ($extraFields === []) {
            return $meta;
        }

        $extraNames = array_map(static fn (FieldDefinition $f): string => $f->logicalName, $extraFields);

        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            [...$meta->fields, ...$extraFields],
            $meta->relations,
            new Layout(
                listFields: [...$meta->layout->listFields, ...$extraNames],
                detailFields: [...$meta->layout->detailFields, ...$extraNames],
            ),
        );
    }

    /** @param array{formulaOnCreate: ?string, formulaOnUpdate: ?string} $formulas */
    private function withFormulas(EntityMeta $meta, array $formulas): EntityMeta
    {
        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            $meta->relations,
            $meta->layout,
            $formulas['formulaOnCreate'],
            $formulas['formulaOnUpdate'],
        );
    }
}
