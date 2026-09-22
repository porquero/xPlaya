<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema;

use Xplaya\Core\Access\Contract\EntityFormulaGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\LayoutGatewayInterface;
use Xplaya\Core\Access\Contract\ListLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\RelationGatewayInterface;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Access\Meta\DetailLayout;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Combines the two origins that resolved the bootstrapping cycle
 * with: EntityRegistry (code - User, Team, Role, Account, Contact, Task,
 * and always the system entities) and DbEntityMetaProvider
 * (entity_definition rows - business entities created via
 * Admin\SchemaSynchronizer). This is now what EntityMetaProviderInterface
 * resolves to; the engine (ScopeResolver, FieldSecurity, DataAccess) still
 * only ever sees the interface, so neither origin - nor this merge - is
 * something it can notice.
 *
 * A name claimed by BOTH sources used to be an unconditional LogicException
 * (still the reflex for a real accident: two sources should never silently
 * pick a winner). There is one deliberate exception: an administrator
 * can open a code-defined entity up for customization
 * (Admin\SchemaSynchronizer::enableCustomization()), which gives it a row
 * here too - on purpose, not by accident. createEntity() itself refuses to
 * create a new entity under a name EntityRegistry already claims,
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
        private readonly RelationGatewayInterface $relations,
        private readonly LayoutGatewayInterface $layouts,
        private readonly ListLayoutGatewayInterface $listLayouts,
        private readonly TableNaming $naming = new TableNaming(),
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
                // A customization row, never a genuine accident -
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

        // Campos calculados: un solo SELECT para TODAS las
        // entidades, nunca uno por entidad - xplaya_entity_formula es
        // independiente de xplaya_entity_definition, así que esto aplica
        // por igual a una entidad de código nunca personalizada, una
        // personalizada, y una creada desde cero.
        $formulasByName = $this->entityFormulas->findAll();
        foreach ($formulasByName as $name => $formula) {
            if (isset($metaByName[$name])) {
                $metaByName[$name] = $this->withFormulas($metaByName[$name], $formula);
            }
        }

        // Relaciones administradas: cada fila de
        // xplaya_relation_definition aporta DOS RelationDefinition, una
        // por lado. Para una fila 'ManyToOne' (createRelation(), la única
        // forma hasta B004): BelongsTo en la entidad "muchos" (la que
        // tiene la columna FK), HasMany en la entidad "uno" - igual que ya
        // conviven las relaciones hardcodeadas de EntityRegistry. Para una
        // fila 'ManyToMany' (createManyToManyRelation(), B004): las dos
        // entidades reciben una relación ManyToMany, cada una nombrada para
        // su propio lado, compartiendo la misma tabla puente dedicada -
        // manyEntity/oneEntity y belongsToName/hasManyName se reusan acá
        // solo como "las dos entidades del par" y "el nombre de cada una
        // para su propio lado" (el par no tiene un orden real). isManaged:
        // true en los dos casos - es justo lo que distingue esta relación
        // (declarada acá, con su propio row en la tabla) de una hardcodeada
        // en una *Definition class; ver el docblock de RelationDefinition
        // sobre por qué el mecanismo genérico de attach/detach de B004 solo
        // se activa cuando esto es true. isset() de sobra: createRelation()/
        // createManyToManyRelation() ya validaron que ambas entidades
        // existían al crearse la relación, y hoy no hay forma de borrar una
        // entidad, pero nunca está de más no asumirlo acá.
        foreach ($this->relations->findAll() as $relation) {
            if ($relation['relationType'] === 'ManyToMany') {
                $viaTable = $relation['viaTable'] !== null ? $this->naming->physical($relation['viaTable']) : null;

                if (isset($metaByName[$relation['manyEntity']])) {
                    $metaByName[$relation['manyEntity']] = $this->withRelations($metaByName[$relation['manyEntity']], [
                        new RelationDefinition($relation['belongsToName'], RelationType::ManyToMany, $relation['oneEntity'], $viaTable, isManaged: true),
                    ]);
                }

                if (isset($metaByName[$relation['oneEntity']])) {
                    $metaByName[$relation['oneEntity']] = $this->withRelations($metaByName[$relation['oneEntity']], [
                        new RelationDefinition($relation['hasManyName'], RelationType::ManyToMany, $relation['manyEntity'], $viaTable, isManaged: true),
                    ]);
                }

                continue;
            }

            if (isset($metaByName[$relation['manyEntity']])) {
                $metaByName[$relation['manyEntity']] = $this->withRelations($metaByName[$relation['manyEntity']], [
                    new RelationDefinition($relation['belongsToName'], RelationType::BelongsTo, $relation['oneEntity'], isManaged: true),
                ]);
            }

            if (isset($metaByName[$relation['oneEntity']])) {
                $metaByName[$relation['oneEntity']] = $this->withRelations($metaByName[$relation['oneEntity']], [
                    new RelationDefinition($relation['hasManyName'], RelationType::HasMany, $relation['manyEntity'], isManaged: true),
                ]);
            }
        }

        // Layouts administrables de detalle/formulario: igual que
        // fórmulas, xplaya_entity_layout es independiente de
        // xplaya_entity_definition, así que esto alcanza por igual a una
        // entidad de código, una personalizada, y una creada desde cero.
        // A diferencia de fórmulas, acá no hace falta reconstruir nada
        // para la entidad que NO tiene fila: el propio constructor de
        // EntityMeta ya le dejó el fallback trivial armado a partir de
        // $layout->detailFields (ver su docblock), y ese layout ya es el
        // definitivo en este punto del pipeline - esta es la última
        // transformación, después de fields/relations/fórmulas.
        foreach ($this->layouts->findAll() as $name => $tree) {
            if (isset($metaByName[$name])) {
                $metaByName[$name] = $this->withDetailLayout($metaByName[$name], $tree);
            }
        }

        // Columnas configurables de la vista lista (B040): igual que el
        // detalle de arriba, xplaya_entity_list_layout es independiente de
        // xplaya_entity_definition, asi que esto alcanza por igual a una
        // entidad de codigo, una personalizada, y una creada desde cero.
        // A diferencia del detalle, aca SI hace falta pisar
        // $meta->layout->listFields entero (no solo agregarle algo) - una
        // entidad sin fila aca simplemente no entra a este loop y se queda
        // con el $listFields que ya traia (el curado a mano de su
        // *Definition de codigo, o el conjunto fijo que
        // Schema\DbEntityMetaProvider arma para una entidad del Entity
        // Manager).
        foreach ($this->listLayouts->findAll() as $name => $columns) {
            if (isset($metaByName[$name]) && $columns !== []) {
                $metaByName[$name] = $this->withListColumns($metaByName[$name], $columns);
            }
        }

        return $this->metaByName = $metaByName;
    }

    /**
     * Bug fix: SchemaSynchronizer (y el handler asincrono de un
     * cambio de tipo de campo) llaman a esto justo despues de cualquier
     * escritura que pueda cambiar lo que all() arma - crear una entidad,
     * agregar un campo, declarar una relacion, fijar una formula, aplicar
     * un backfill. Antes de que este metodo existiera, nada invalidaba
     * nunca: un has()/get() llamado ANTES de la escritura - el guard de
     * SchemaSynchronizer::createEntity(), a proposito, evaluado contra el
     * nombre que todavia no existe - dejaba memoizada esa foto vieja para
     * el resto del request, y todo lo que viniera despues seguia viendo la
     * entidad recien creada como inexistente aunque la fila ya estuviera en
     * la base. $dbDefinitions tiene su propia memoizacion independiente
     * (mismo motivo, ver esa clase) - hay que invalidar las dos, no solo la
     * de aca; $codeDefinitions se invalida tambien por uniformidad, aunque
     * nunca tenga nada real que descartar (ver su propio invalidate()).
     */
    public function invalidate(): void
    {
        $this->metaByName = null;
        $this->codeDefinitions->invalidate();
        $this->dbDefinitions->invalidate();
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
            searchFields: $meta->searchFields,
        );
    }

    /**
     * @param array<int, RelationDefinition> $extraRelations
     */
    private function withRelations(EntityMeta $meta, array $extraRelations): EntityMeta
    {
        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            [...$meta->relations, ...$extraRelations],
            $meta->layout,
            $meta->formula,
            searchFields: $meta->searchFields,
        );
    }

    private function withFormulas(EntityMeta $meta, ?string $formula): EntityMeta
    {
        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            $meta->relations,
            $meta->layout,
            $formula,
            searchFields: $meta->searchFields,
        );
    }

    /** @param array<int, array{cells: array<int, array{type: string, name?: string, width: int}>}> $tree */
    private function withDetailLayout(EntityMeta $meta, array $tree): EntityMeta
    {
        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            $meta->relations,
            $meta->layout,
            $meta->formula,
            DetailLayout::fromStoredArray($tree),
            searchFields: $meta->searchFields,
        );
    }

    /** @param array<int, string> $columns */
    private function withListColumns(EntityMeta $meta, array $columns): EntityMeta
    {
        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            $meta->relations,
            new Layout(
                listFields: $columns,
                detailFields: $meta->layout->detailFields,
            ),
            $meta->formula,
            $meta->detailLayout,
            searchFields: $meta->searchFields,
        );
    }
}
