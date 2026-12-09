<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema;

use Xplaya\Core\Access\Contract\EntityDefinitionGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\FieldEnumValueGatewayInterface;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldEnumOption;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * The Phase 2 half of EntityMetaProviderInterface promised in EntityRegistry's
 * own docblock: this one builds EntityMeta from `entity_definition` /
 * `field_definition` rows instead of hand-written PHP classes.
 *
 * It does NOT extend EntityDefinition - that class's toMeta() is `final`
 * and shaped for a hand-written subclass's ergonomics. Instead
 * this constructs EntityMeta/FieldDefinition/Layout directly, synthesizing
 * the same system fields every *Definition class declares by hand - see
 * TaskDefinition for the reference shape this mirrors field-for-field
 * (Account/Contact used to be that reference shape too, until they became
 * DB-defined themselves - ver database/schema.sql, sección 5c).
 *
 * Only entities and fields with is_ready = true are ever visible here -
 * the same gate SchemaSynchronizer flips only after verifying against
 * information_schema.
 */
final class DbEntityMetaProvider implements EntityMetaProviderInterface
{
    /** @var array<string, EntityMeta>|null Built once, on first access - same memoisation as EntityRegistry. */
    private ?array $metaByName = null;

    /**
     * @var array<string, array<string, array<int, array{value: string, label: string}>>>|null
     *      entityDefinitionId => logicalName => valores (FieldEnumValueGatewayInterface::findAllActive()),
     *      cacheado por separado de $metaByName porque findExtraFieldsFor()
     *      lo necesita también FUERA del loop de all() (ver esa función).
     */
    private ?array $enumOptionsByEntity = null;

    public function __construct(
        private readonly EntityDefinitionGatewayInterface $gateway,
        private readonly FieldEnumValueGatewayInterface $enumValues,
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

        $metaByName = [];
        foreach ($this->gateway->findReadyEntities() as $entity) {
            $metaByName[$entity['name']] = $this->toMeta($entity);
        }

        return $this->metaByName = $metaByName;
    }

    /**
     * Bug fix: sin esto, SchemaSynchronizer podia crear una entidad
     * o agregarle un campo y que esta clase siguiera devolviendo, para el
     * resto del mismo request/test, la foto de ANTES de esa escritura -
     * cualquier has()/get() posterior fallaba como "desconocida" aunque la
     * fila ya estuviera en la base. CompositeEntityMetaProvider::invalidate()
     * llama a esto ademas de limpiar su propia cache - las dos memoizan por
     * separado, invalidar una sola no alcanza.
     */
    public function invalidate(): void
    {
        $this->metaByName = null;
        $this->enumOptionsByEntity = null;
    }

    /** @return array<string, array<string, array<int, array{value: string, label: string}>>> */
    private function enumOptionsByEntity(): array
    {
        return $this->enumOptionsByEntity ??= $this->enumValues->findAllActive();
    }

    /**
     * The business fields a customization row (SchemaSynchronizer::
     * enableCustomization()) added on top of a CODE-defined
     * entity - never called for a genuinely DB-defined entity, which gets
     * its fields through all()/toMeta() like everything else.
     * CompositeEntityMetaProvider is the only caller: when a name exists
     * in BOTH EntityRegistry and here, that can only mean an admin opened
     * it up for customization (createEntity() refuses the name otherwise)
     * - it merges these onto the code EntityMeta instead of
     * synthesizing a second, redundant set of system fields for it.
     *
     * @return array<int, FieldDefinition>
     */
    public function findExtraFieldsFor(string $name): array
    {
        foreach ($this->gateway->findReadyEntities() as $entity) {
            if ($entity['name'] === $name) {
                return $this->businessFields($entity['id']);
            }
        }

        return [];
    }

    /**
     * What the administrator chose in "Opciones" for an entity DEFINED IN
     * CODE; null in each key means "follow the class".
     *
     * @return array{editableByDefault: ?bool, recordsHistory: ?bool}
     */
    public function findOverridesFor(string $name): array
    {
        foreach ($this->gateway->findReadyEntities() as $entity) {
            if ($entity['name'] === $name) {
                return [
                    'editableByDefault' => $entity['editableByDefaultOverride'] ?? null,
                    'recordsHistory' => $entity['recordsHistoryOverride'] ?? null,
                ];
            }
        }

        return ['editableByDefault' => null, 'recordsHistory' => null];
    }

    /** @return array<int, FieldDefinition> */
    private function businessFields(string $entityDefinitionId): array
    {
        $enumOptionsByField = $this->enumOptionsByEntity()[$entityDefinitionId] ?? [];

        $business = [];
        foreach ($this->gateway->findReadyFields($entityDefinitionId) as $row) {
            $type = FieldType::from($row['type']);
            $deprecated = $row['deprecated'] ?? false;

            // B034: enumSourceEntity y el catalogo estatico son
            // mutuamente excluyentes - si el campo tiene una entidad
            // fuente configurada, el catalogo de xplaya_field_enum_value
            // (si por lo que sea todavia tiene filas) se ignora del todo
            // acá en vez de en cada consumidor de $enumOptions. Apagar
            // la fuente (SchemaSynchronizer::setFieldEnumSource(..., null))
            // hace que este mismo `if` vuelva a poblarlo desde el
            // catalogo, sin que nada se haya borrado mientras tanto.
            $enumSourceEntity = $type === FieldType::Enum ? ($row['enumSourceEntity'] ?? null) : null;

            $enumOptions = [];
            if ($type === FieldType::Enum && $enumSourceEntity === null) {
                foreach ($enumOptionsByField[$row['logicalName']] ?? [] as $option) {
                    $enumOptions[] = new FieldEnumOption($option['value'], $option['label'], $option['color'] ?? null);
                }
            }

            $business[] = new FieldDefinition(
                $row['logicalName'],
                $row['column'],
                $type,
                $deprecated ? FieldVisibility::Deprecated : FieldVisibility::Standard,
                $row['nullable'],
                $row['isPersonalData'],
                $row['format'] ?? null,
                $enumOptions,
                $row['required'] ?? false,
                $row['requiredDefault'] ?? null,
                $enumSourceEntity,
                $row['linkTemplate'] ?? null,
                $row['validationPattern'] ?? null,
                $row['helpText'] ?? null,
                $row['datePrecision'] ?? null,
                $row['defaultExpression'] ?? null,
                $row['readOnly'] ?? false,
                $row['actionsTarget'] ?? null,
                $row['matrixColumns'] ?? [],
                $row['matrixActions'] ?? false,
            );
        }

        return $business;
    }

    /**
     * @param array{
     *     id: string, name: string, tableName: string,
     *     supportsOwnScope: bool, supportsTeamScope: bool,
     *     editableByDefault?: bool,
     *     recordsHistory?: bool,
     * } $entity
     */
    private function toMeta(array $entity): EntityMeta
    {
        $business = $this->businessFields($entity['id']);
        $layoutNames = array_values(array_map(
            static fn (FieldDefinition $f): string => $f->logicalName,
            array_filter($business, static fn (FieldDefinition $f): bool => $f->visibility !== FieldVisibility::Deprecated),
        ));

        $fields = [
            new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
            ...$business,
            new FieldDefinition('createdAt', 'created_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('modifiedAt', 'modified_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('createdById', 'created_by_id', FieldType::Id, FieldVisibility::System),
            new FieldDefinition('modifiedById', 'modified_by_id', FieldType::Id, FieldVisibility::System),
        ];

        if ($entity['supportsOwnScope']) {
            $fields[] = new FieldDefinition('assignedUserId', 'assigned_user_id', FieldType::Id, FieldVisibility::Standard);
        }

        $fields[] = new FieldDefinition('deleted', 'deleted', FieldType::Bool, FieldVisibility::System, nullable: false);

        // Bug fix: sin esto, EntityDetailPageController::teams() -
        // que resuelve "Equipos" de la franja fija de auditoría vía
        // DataAccess::relate($type, $id, 'teams', ...) - nunca encontraba
        // esta relación para una entidad del Entity Manager (acá $relations
        // era SIEMPRE [], a diferencia de TaskDefinition, que la declara a
        // mano). La escritura (EntityTeamsController -> replaceTeams(),
        // directo sobre entity_team) nunca pasaba por acá y por eso
        // funcionaba igual - la franja solo mostraba "Equipos" vacío pase
        // lo que pase en la base. Invisible hasta ahora porque ninguna
        // entidad del Entity Manager tenía supportsTeamScope=true antes de
        // que ese flag pasara a tener default true. isManaged: false (el
        // default), igual que Task.teams - a propósito, para que
        // relatedSections() NO la sume también al panel genérico de
        // "registros relacionados" (ver el docblock de esa relación en
        // TaskDefinition).
        // Bug propio de esta misma corrección (no de la franja fija de
        // auditoría original): viaTable tiene que ser el nombre FÍSICO
        // ('xplaya_entity_team'), no el lógico - exactamente como
        // EntityDefinition::toMeta() ya lo hace para una relación de
        // código (Task.teams incluida) vía $naming->physical($r->viaTable).
        // Con el lógico sin convertir, DataAccess::relateViaJunction()'s
        // $isGeneric (que compara contra el FÍSICO) daba false, así que
        // resolvía "teams" como si fuera una tabla puente DEDICADA -
        // derivando la columna del nombre de la entidad vía
        // JunctionNaming::columnFor() en vez de usar las columnas fijas
        // entity_type/entity_id/team_id. Para un nombre con espacio o
        // tilde ("Esta sí") eso produce un identificador SQL inválido y
        // explota con SyntaxErrorException al cargar el detalle; para un
        // nombre "normal" (p. ej. "Vendor") hubiera dado el error más
        // discreto de una columna 'vendor_id' inexistente en entity_team -
        // roto en los dos casos, solo que uno de los dos rompe más
        // ruidosamente.
        $relations = $entity['supportsTeamScope']
            ? [new RelationDefinition('teams', RelationType::ManyToMany, 'Team', viaTable: $this->naming->physical('entity_team'))]
            : [];

        return new EntityMeta(
            $entity['name'],
            $this->naming->physical($entity['tableName']),
            $entity['supportsOwnScope'],
            $entity['supportsTeamScope'],
            $fields,
            $relations,
            new Layout(
                listFields: $layoutNames,
                // createdAt/modifiedAt NO van acá: la franja fija de
                // auditoría ya los muestra arriba del detalle
                // para toda entidad, código o administrada por igual -
                // repetirlos acá era un duplicado literal, reportado en
                // vivo, que quedó de antes de que esa franja existiera.
                detailFields: $layoutNames,
            ),
            // B039: '?? false' (no un valor que findReadyEntities() vaya a
            // omitir de verdad) es solo para no obligar a los fakes de
            // CompositeEntityMetaProviderTest a declarar esta clave -
            // mismo criterio defensivo que el resto de las claves
            // opcionales de este archivo (required/requiredDefault, etc.).
            editableByDefault: $entity['editableByDefault'] ?? false,
            recordsHistory: $entity['recordsHistory'] ?? true,
        );
    }
}
