<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Xplaya\Core\Access\Contract\EntityFormulaGatewayInterface;
use Xplaya\Core\Access\Contract\FieldDependencyGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\LayoutGatewayInterface;
use Xplaya\Core\Access\Contract\ListLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\SearchLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\SmallDetailLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\SmallListLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\RelationButtonLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\RelationGatewayInterface;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Access\Meta\DetailLayout;
use Xplaya\Core\Access\Meta\FieldDependency;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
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
    /**
     * (B042) Clave unica del unico valor que esta clase guarda en
     * $cache - todo entity_definition/field_definition/layout/formula/
     * relacion junto, nunca una entrada por entidad: all() ya construye
     * el mapa completo en una sola pasada, y separarlo por entidad no
     * ahorraria ninguna consulta (las de mas peso - findAll() de
     * formulas/relaciones/los cuatro layouts, y el propio findReadyFields()
     * por entidad de DbEntityMetaProvider - igual se disparan todas juntas
     * la primera vez que CUALQUIER entidad se pide).
     */
    private const CACHE_KEY = 'xplaya.entity_meta';

    /** @var array<string, EntityMeta>|null Memoizacion de PROCESO (un solo request) - ver el docblock de $cache para la de entre requests. */
    private ?array $metaByName = null;

    public function __construct(
        private readonly EntityRegistry $codeDefinitions,
        private readonly DbEntityMetaProvider $dbDefinitions,
        private readonly EntityFormulaGatewayInterface $entityFormulas,
        private readonly RelationGatewayInterface $relations,
        private readonly LayoutGatewayInterface $layouts,
        private readonly ListLayoutGatewayInterface $listLayouts,
        private readonly SmallListLayoutGatewayInterface $smallListLayouts,
        private readonly SmallDetailLayoutGatewayInterface $smallDetailLayouts,
        private readonly RelationButtonLayoutGatewayInterface $relationButtonLayouts,
        /**
         * (B042) Cachea el resultado ENTERO de all() entre requests -
         * $metaByName de arriba ya evitaba reconstruirlo dos veces en el
         * MISMO request, pero cada request nuevo volvia a pagar entity_
         * definition + field_definition (una consulta POR entidad, ver
         * DbEntityMetaProvider::all()) + formula + relation + los cuatro
         * layouts, siempre, aunque nada haya cambiado desde la ultima vez -
         * es puro catalogo de esquema, nunca datos de fila ni nada que
         * dependa del actor (la ACL se aplica despues, en DataAccess/
         * FieldSecurity, sobre el EntityMeta que sea). invalidate() de mas
         * abajo es el UNICO lugar que lo vacia, y ya es el mismo metodo que
         * SchemaSynchronizer llama despues de cada escritura - no hace
         * falta ningun gancho nuevo. cache.app (framework.yaml) resuelve a
         * FilesystemAdapter por defecto: sobrevive entre requests sin
         * infraestructura extra, y un administrador puede subir a APCu o
         * Redis despues cambiando solo esa linea de config.
         */
        private readonly CacheInterface $cache,
        private readonly TableNaming $naming = new TableNaming(),
        private readonly ?FieldDependencyGatewayInterface $fieldDependencies = null,
        private readonly ?SearchLayoutGatewayInterface $searchLayouts = null,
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

        return $this->metaByName = $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            return $this->buildAll();
        });
    }

    /** @return array<string, EntityMeta> */
    private function buildAll(): array
    {
        $metaByName = $this->codeDefinitions->all();

        foreach ($this->dbDefinitions->all() as $name => $meta) {
            if (isset($metaByName[$name])) {
                // A customization row, never a genuine accident -
                // createEntity() already refuses this name (see class
                // docblock). $meta itself (a full, independently-synthesized
                // EntityMeta) is discarded here on purpose - only the extra
                // fields the customization row actually added matter; the
                // code entity already has its own system fields.
                $metaByName[$name] = $this->withOptionOverrides(
                    $this->withExtraFields($this->withScope($metaByName[$name], $meta->supportsOwnScope, $meta->supportsTeamScope), $name),
                    $name,
                );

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

            // B005 (Uno a Uno): mismo lado "muchos" que una fila
            // 'ManyToOne' (BelongsTo comun, misma columna FK, mismo
            // counterpartName) - lo unico que cambia es el lado reciproco,
            // que recibe HasOne en vez de HasMany (EntityDetailPageController
            // lo muestra como campo simple, no como panel de "registros
            // relacionados" - ver oneToOneFields()). La restriccion UNIQUE
            // en si vive solo en la base (SchemaGateway::addUniqueKey()),
            // nunca en este RelationDefinition: relate() no la necesita
            // para resolver correctamente, simplemente nunca ve mas de una
            // fila.
            if ($relation['relationType'] === 'OneToOne') {
                if (isset($metaByName[$relation['manyEntity']])) {
                    $metaByName[$relation['manyEntity']] = $this->withRelations($metaByName[$relation['manyEntity']], [
                        new RelationDefinition(
                            $relation['belongsToName'],
                            RelationType::BelongsTo,
                            $relation['oneEntity'],
                            isManaged: true,
                            counterpartName: $relation['hasManyName'],
                        ),
                    ]);
                }

                if (isset($metaByName[$relation['oneEntity']])) {
                    $metaByName[$relation['oneEntity']] = $this->withRelations($metaByName[$relation['oneEntity']], [
                        new RelationDefinition(
                            $relation['hasManyName'],
                            RelationType::HasOne,
                            $relation['manyEntity'],
                            isManaged: true,
                            counterpartName: $relation['belongsToName'],
                        ),
                    ]);
                }

                continue;
            }

            if (isset($metaByName[$relation['manyEntity']])) {
                $metaByName[$relation['manyEntity']] = $this->withRelations($metaByName[$relation['manyEntity']], [
                    new RelationDefinition(
                        $relation['belongsToName'],
                        RelationType::BelongsTo,
                        $relation['oneEntity'],
                        isManaged: true,
                        counterpartName: $relation['hasManyName'],
                    ),
                ]);
            }

            if (isset($metaByName[$relation['oneEntity']])) {
                $metaByName[$relation['oneEntity']] = $this->withRelations($metaByName[$relation['oneEntity']], [
                    new RelationDefinition(
                        $relation['hasManyName'],
                        RelationType::HasMany,
                        $relation['manyEntity'],
                        isManaged: true,
                        counterpartName: $relation['belongsToName'],
                    ),
                ]);
            }
        }

        // Botones opcionales del panel de registros relacionados (B048,
        // pedido de Cristian: "los botones ... son opcionales segun
        // contexto del proceso y relacion padre-hijo") - excepcion puntual
        // por (entidad PADRE, relacion), independiente del default GLOBAL
        // que cada entidad HIJA trae en su propio Layout::
        // $smallListShowCreateButton/$smallListShowAttachButton (layout/
        // small-list, resuelto recien en EntityDetailPageController::
        // relatedSections() porque ahi es donde se conoce el default de
        // la entidad hija - ver RelationDefinition::effectiveShowCreateButton()).
        // Corre DESPUES del loop de relaciones de arriba a proposito: solo
        // asi $meta->relations ya tiene tanto las hardcodeadas de la
        // *Definition de codigo como las administradas via Entity Manager,
        // asi que una excepcion puede pisar cualquiera de las dos por
        // igual.
        foreach ($this->relationButtonLayouts->findAll() as $parentName => $settingsByRelationName) {
            if (isset($metaByName[$parentName])) {
                $metaByName[$parentName] = $this->withRelationButtonOverrides($metaByName[$parentName], $settingsByRelationName);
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

        // Campos de búsqueda configurables por entidad: una entidad sin fila
        // (o con lista vacía) conserva los que ya traía.
        foreach ($this->searchLayouts?->findAll() ?? [] as $name => $fields) {
            if (isset($metaByName[$name]) && $fields !== []) {
                $metaByName[$name] = $this->withSearchFields($metaByName[$name], $fields);
            }
        }

        // Columnas compactas (B041) y, desde B048, los dos flags globales
        // de mostrar/ocultar boton (Layout::$smallListShowCreateButton/
        // $smallListShowAttachButton) - misma logica que el listado de
        // arriba para las columnas (una entidad sin fila aca se queda con
        // el default que EntityMeta ya resolvio sola - Layout::
        // $smallListFields de su *Definition de codigo, o EntityMeta::
        // DEFAULT_SMALL_FIELDS filtrado contra sus campos reales), pero
        // los dos flags SI se aplican aunque $columns venga vacio - a
        // diferencia de las columnas, un array vacio no es "todavia no se
        // guardo nada" para ellos (ver el docblock de
        // SmallListLayoutGatewayInterface::save()).
        foreach ($this->smallListLayouts->findAll() as $name => $row) {
            if (!isset($metaByName[$name])) {
                continue;
            }

            if ($row['columns'] !== []) {
                $metaByName[$name] = $this->withSmallListColumns($metaByName[$name], $row['columns']);
            }

            $metaByName[$name] = $this->withSmallListButtonDefaults($metaByName[$name], $row['showCreateButton'], $row['showAttachButton']);
        }

        // Detalle compacto (B041): a diferencia del detalle completo de
        // mas arriba (withDetailLayout(), incondicional), aca SI se
        // descarta un arbol vacio guardado - ver el docblock de
        // SmallDetailLayoutGatewayInterface sobre por que: no existe
        // ningun flujo de "resetear a vacio a proposito" para esta
        // pantalla, asi que un arbol vacio solo puede significar "todavia
        // no se guardo nada explicito".
        foreach ($this->smallDetailLayouts->findAll() as $name => $tree) {
            if (isset($metaByName[$name]) && $tree !== []) {
                $metaByName[$name] = $this->withSmallDetailLayout($metaByName[$name], $tree);
            }
        }

        // Dependencias entre campos: un solo SELECT para todas las
        // entidades. Va al final del pipeline, pero cada with*() de arriba
        // igual reenvía la propiedad (un paso futuro que se agregue después
        // de este no debe perderla).
        foreach ($this->fieldDependencies?->findAll() ?? [] as $name => $rows) {
            if (isset($metaByName[$name])) {
                $metaByName[$name] = $this->withFieldDependencies($metaByName[$name], array_map(FieldDependency::fromStoredArray(...), $rows));
            }
        }

        return $metaByName;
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
        $this->cache->delete(self::CACHE_KEY);
        $this->codeDefinitions->invalidate();
        $this->dbDefinitions->invalidate();
    }

    /** @param array<int, FieldDependency> $dependencies */
    private function withFieldDependencies(EntityMeta $meta, array $dependencies): EntityMeta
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
            $meta->detailLayout,
            searchFields: $meta->searchFields,
            smallDetailLayout: $meta->smallDetailLayout,
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $dependencies,
        );
    }

    /**
     * The scope the administrator chose in "Opciones" for an entity defined
     * in code ($own/$team come from its row). When it turns a scope ON that
     * the class does not declare, the pieces that scope needs are added: the
     * assigned user field, and the teams relation. Turning one off only flips
     * the flag - the class's own fields and relations stay.
     */
    private function withScope(EntityMeta $meta, bool $own, bool $team): EntityMeta
    {
        if ($own === $meta->supportsOwnScope && $team === $meta->supportsTeamScope) {
            return $meta;
        }

        $fields = $meta->fields;
        if ($own && $meta->fieldByLogicalName('assignedUserId') === null) {
            $fields[] = new FieldDefinition('assignedUserId', 'assigned_user_id', FieldType::Id, FieldVisibility::Standard);
        }

        $relations = $meta->relations;
        if ($team && $meta->relation('teams') === null) {
            $relations[] = new RelationDefinition('teams', RelationType::ManyToMany, 'Team', viaTable: $this->naming->physical('entity_team'));
        }

        return new EntityMeta(
            $meta->name,
            $meta->table,
            $own,
            $team,
            $fields,
            $relations,
            $meta->layout,
            $meta->formula,
            $meta->detailLayout,
            searchFields: $meta->searchFields,
            smallDetailLayout: $meta->smallDetailLayout,
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }

    /**
     * What the administrator chose in "Opciones" for an entity defined in
     * code wins over what its class says; an option left alone keeps
     * following the class.
     */
    private function withOptionOverrides(EntityMeta $meta, string $name): EntityMeta
    {
        $overrides = $this->dbDefinitions->findOverridesFor($name);
        if ($overrides['editableByDefault'] === null && $overrides['recordsHistory'] === null) {
            return $meta;
        }

        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            $meta->relations,
            $meta->layout,
            $meta->formula,
            $meta->detailLayout,
            searchFields: $meta->searchFields,
            smallDetailLayout: $meta->smallDetailLayout,
            editableByDefault: $overrides['editableByDefault'] ?? $meta->editableByDefault,
            recordsHistory: $overrides['recordsHistory'] ?? $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }

    private function withExtraFields(EntityMeta $meta, string $name): EntityMeta
    {
        $extraFields = $this->dbDefinitions->findExtraFieldsFor($name);
        if ($extraFields === []) {
            return $meta;
        }

        // An extra field that has the name of a field the code already
        // declares REPLACES it, in the same position: that is how a code
        // field (a native ENUM column, say) becomes administrable without
        // moving in the layouts or appearing twice. Only the really new
        // ones are appended.
        $extraByName = [];
        foreach ($extraFields as $extra) {
            $extraByName[$extra->logicalName] = $extra;
        }
        $fields = [];
        foreach ($meta->fields as $field) {
            $fields[] = $extraByName[$field->logicalName] ?? $field;
            unset($extraByName[$field->logicalName]);
        }
        $fields = [...$fields, ...array_values($extraByName)];
        $extraNames = array_keys($extraByName);

        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $fields,
            $meta->relations,
            new Layout(
                listFields: [...$meta->layout->listFields, ...$extraNames],
                detailFields: [...$meta->layout->detailFields, ...$extraNames],
                smallListFields: $meta->layout->smallListFields,
                smallDetailFields: $meta->layout->smallDetailFields,
                listColumnWidths: $meta->layout->listColumnWidths,
                smallListColumnWidths: $meta->layout->smallListColumnWidths,
                listCurrencyHidden: $meta->layout->listCurrencyHidden,
                smallListCurrencyHidden: $meta->layout->smallListCurrencyHidden,
                listLinks: $meta->layout->listLinks,
                smallListLinks: $meta->layout->smallListLinks,
                listSort: $meta->layout->listSort,
                smallListSort: $meta->layout->smallListSort,
            ),
            searchFields: $meta->searchFields,
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }

    /**
     * Separa el array crudo que ListLayoutGatewayInterface::findAll()/
     * SmallListLayoutGatewayInterface::findAll() devuelve (pedido de
     * Cristian: ancho explícito por columna, en % o px, estilo EspoCRM -
     * ver el docblock de Access\Meta\Layout::$listColumnWidths sobre por
     * qué) en la lista de nombres de campo de siempre más el mapa de
     * anchos - tolera DOS formas de elemento a la vez, a propósito:
     * `string` (formato viejo, cualquier fila guardada ANTES de este
     * cambio, y los fakes de CompositeEntityMetaProviderTest que ya
     * pasaban arrays de strings) y `array{field: string, width?: ?string}`
     * (formato nuevo, lo que SchemaSynchronizer::setListColumns()/
     * setSmallListColumns() arman desde acá en más). Un elemento sin
     * ancho explícito (`width` ausente, null, o cadena vacía) simplemente
     * no entra al mapa - mismo "reparto proporcional" de siempre.
     *
     * @param array<int, string|array{field: string, width?: ?string, noCurrency?: bool, link?: bool}> $columns
     * @return array{0: array<int, string>, 1: array<string, string>, 2: array<int, string>, 3: array<string, bool>, 4: array<string, string>}
     */
    private function splitColumnsAndWidths(array $columns): array
    {
        $fields = [];
        $widths = [];
        $hiddenCurrency = [];
        $links = [];
        $sort = [];
        $sortPositions = [];

        foreach ($columns as $entry) {
            if (is_string($entry)) {
                $fields[] = $entry;
                continue;
            }

            if (!is_array($entry) || !isset($entry['field']) || !is_string($entry['field'])) {
                continue;
            }

            $fields[] = $entry['field'];
            $width = $entry['width'] ?? null;
            if (is_string($width) && $width !== '') {
                $widths[$entry['field']] = $width;
            }
            if (($entry['noCurrency'] ?? false) === true) {
                $hiddenCurrency[] = $entry['field'];
            }
            if (isset($entry['link']) && is_bool($entry['link'])) {
                $links[$entry['field']] = $entry['link'];
            }
            if (in_array($entry['sort'] ?? null, ['asc', 'desc'], true)) {
                $sort[$entry['field']] = $entry['sort'];
                $sortPositions[$entry['field']] = (int) ($entry['sortPosition'] ?? 0);
            }
        }

        uksort($sort, static fn (string $a, string $b): int => $sortPositions[$a] <=> $sortPositions[$b]);

        return [$fields, $widths, $hiddenCurrency, $links, $sort];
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
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }

    /**
     * @param array<string, array{showCreateButton: ?bool, showAttachButton: ?bool, visible?: bool, position?: ?int}> $settingsByRelationName
     *        Nombre de relacion => flags, SOLO para las relaciones de
     *        $meta que tienen fila guardada (RelationButtonLayoutGatewayInterface::
     *        saveAll() nunca guarda una relacion en estado "heredar en
     *        los dos botones", ver su docblock) - una relacion de $meta
     *        ausente de este mapa simplemente no se toca, y se queda con
     *        el (null, null) que ya traia desde su *Definition de codigo o
     *        desde el loop de relaciones administradas de arriba.
     */
    private function withRelationButtonOverrides(EntityMeta $meta, array $settingsByRelationName): EntityMeta
    {
        if ($settingsByRelationName === []) {
            return $meta;
        }

        $relations = array_map(
            static function (RelationDefinition $relation) use ($settingsByRelationName): RelationDefinition {
                if (!isset($settingsByRelationName[$relation->name])) {
                    return $relation;
                }

                $flags = $settingsByRelationName[$relation->name];

                return new RelationDefinition(
                    $relation->name,
                    $relation->type,
                    $relation->targetEntity,
                    $relation->viaTable,
                    $relation->isManaged,
                    $flags['showCreateButton'],
                    $flags['showAttachButton'],
                    // B005: preservar $counterpartName - esta reconstrucción
                    // solo pisa los dos flags de botón, nunca debería vaciar
                    // el nombre de la relación recíproca que fkColumnFor()
                    // necesita (si se omitiera acá, cualquier relación con
                    // un override de botón configurado perdería la columna
                    // FK exacta y relate() volvería a tener que adivinar).
                    $relation->counterpartName,
                    $flags['visible'] ?? true,
                    $flags['position'] ?? null,
                    $flags['gridEdit'] ?? false,
                );
            },
            $meta->relations,
        );

        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            $relations,
            $meta->layout,
            $meta->formula,
            searchFields: $meta->searchFields,
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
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
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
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
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }

    /** @param array<int, string> $fields */
    private function withSearchFields(EntityMeta $meta, array $fields): EntityMeta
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
            $meta->detailLayout,
            searchFields: $fields,
            smallDetailLayout: $meta->smallDetailLayout,
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }

    /** @param array<int, string|array{field: string, width?: ?string, noCurrency?: bool, link?: bool}> $columns */
    private function withListColumns(EntityMeta $meta, array $columns): EntityMeta
    {
        [$fields, $widths, $hiddenCurrency, $links, $sort] = $this->splitColumnsAndWidths($columns);

        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            $meta->relations,
            new Layout(
                listFields: $fields,
                detailFields: $meta->layout->detailFields,
                smallListFields: $meta->layout->smallListFields,
                smallDetailFields: $meta->layout->smallDetailFields,
                listColumnWidths: $widths,
                smallListColumnWidths: $meta->layout->smallListColumnWidths,
                listCurrencyHidden: $hiddenCurrency,
                smallListCurrencyHidden: $meta->layout->smallListCurrencyHidden,
                listLinks: $links,
                smallListLinks: $meta->layout->smallListLinks,
                listSort: $sort,
                smallListSort: $meta->layout->smallListSort,
            ),
            $meta->formula,
            $meta->detailLayout,
            searchFields: $meta->searchFields,
            smallDetailLayout: $meta->smallDetailLayout,
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }

    /** @param array<int, string|array{field: string, width?: ?string, noCurrency?: bool, link?: bool}> $columns */
    private function withSmallListColumns(EntityMeta $meta, array $columns): EntityMeta
    {
        [$fields, $widths, $hiddenCurrency, $links, $sort] = $this->splitColumnsAndWidths($columns);

        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            $meta->relations,
            new Layout(
                listFields: $meta->layout->listFields,
                detailFields: $meta->layout->detailFields,
                smallListFields: $fields,
                smallDetailFields: $meta->layout->smallDetailFields,
                listColumnWidths: $meta->layout->listColumnWidths,
                smallListColumnWidths: $widths,
                listCurrencyHidden: $meta->layout->listCurrencyHidden,
                smallListCurrencyHidden: $hiddenCurrency,
                listLinks: $meta->layout->listLinks,
                smallListLinks: $links,
                listSort: $meta->layout->listSort,
                smallListSort: $sort,
            ),
            $meta->formula,
            $meta->detailLayout,
            searchFields: $meta->searchFields,
            smallDetailLayout: $meta->smallDetailLayout,
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }

    private function withSmallListButtonDefaults(EntityMeta $meta, ?bool $showCreateButton, ?bool $showAttachButton): EntityMeta
    {
        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            $meta->relations,
            new Layout(
                listFields: $meta->layout->listFields,
                detailFields: $meta->layout->detailFields,
                smallListFields: $meta->layout->smallListFields,
                smallDetailFields: $meta->layout->smallDetailFields,
                listColumnWidths: $meta->layout->listColumnWidths,
                smallListColumnWidths: $meta->layout->smallListColumnWidths,
                smallListShowCreateButton: $showCreateButton,
                smallListShowAttachButton: $showAttachButton,
                listCurrencyHidden: $meta->layout->listCurrencyHidden,
                smallListCurrencyHidden: $meta->layout->smallListCurrencyHidden,
                listLinks: $meta->layout->listLinks,
                smallListLinks: $meta->layout->smallListLinks,
                listSort: $meta->layout->listSort,
                smallListSort: $meta->layout->smallListSort,
            ),
            $meta->formula,
            $meta->detailLayout,
            searchFields: $meta->searchFields,
            smallDetailLayout: $meta->smallDetailLayout,
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }

    /** @param array<int, array{cells: array<int, array{type: string, name?: string, width: int}>}> $tree */
    private function withSmallDetailLayout(EntityMeta $meta, array $tree): EntityMeta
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
            $meta->detailLayout,
            searchFields: $meta->searchFields,
            smallDetailLayout: DetailLayout::fromStoredArray($tree),
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }
}
