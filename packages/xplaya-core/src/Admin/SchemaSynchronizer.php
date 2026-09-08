<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\DefaultRolePermissionGatewayInterface;
use Xplaya\Core\Access\Contract\EntityFormulaGatewayInterface;
use Xplaya\Core\Access\Contract\FormulaEvaluatorInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\MenuGatewayInterface;
use Xplaya\Core\Access\Contract\RelationGatewayInterface;
use Xplaya\Core\Access\Contract\SchemaGatewayInterface;
use Xplaya\Core\Access\Contract\SchemaJobDispatcherInterface;
use Xplaya\Core\Access\Contract\SchemaLockInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\SchemaJobStatus;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\SchemaJob;

/**
 * The one authorized path from "an administrator wants this" to "the table
 * matches" - docs/10 §1. Covers: creating an entity, adding a field when
 * the operation is instant (docs/10 §7), and changing a field's type via
 * expand-and-contract (docs/10 §8). Type-change is the only operation that
 * touches the lock and the async machinery - the other two stay fully
 * synchronous, exactly as before.
 *
 * Lives in the Admin layer reserved in deptrac.yaml since before this
 * class existed - the one layer of the core allowed to depend on both
 * Access and Schema, because it is the part that will not travel in a
 * trimmed-down xplaya/access package (docs/11 §4). It never imports a
 * Symfony class (CLAUDE.md regla 13) - SchemaJobDispatcherInterface and
 * SchemaLockInterface are the seams into Messenger and Lock.
 */
final class SchemaSynchronizer
{
    /** FieldType::Id is always the synthesized primary key; FieldType::Enum has no value-set storage in this schema yet (docs/10 §7). */
    private const UNSUPPORTED_FIELD_TYPES = [FieldType::Id, FieldType::Enum];

    /**
     * Only conversions where MySQL's CAST() is deterministic and does not
     * silently lose or reject data are allowed (docs/10 §8) - notably,
     * nothing converts *into* Int, Decimal, or DateTime from text, because
     * that is exactly where a real row's data can turn out not to be
     * convertible and the backfill would fail mid-way for a reason no one
     * could have predicted from the type alone.
     *
     * @var array<string, list<FieldType>>
     */
    private const SUPPORTED_TYPE_TRANSITIONS = [
        'Int' => [FieldType::Decimal, FieldType::String, FieldType::Text],
        'Decimal' => [FieldType::String, FieldType::Text],
        'Bool' => [FieldType::Int],
        'DateTime' => [FieldType::String],
    ];

    private const LOCK_RESOURCE = 'xplaya_schema_sync';
    private const LOCK_TTL_SECONDS = 300.0;

    public function __construct(
        private readonly SchemaGatewayInterface $schema,
        private readonly IdGeneratorInterface $ids,
        private readonly SchemaJobDispatcherInterface $dispatcher,
        private readonly SchemaLockInterface $lock,
        private readonly EntityMetaProviderInterface $entities,
        private readonly FormulaEvaluatorInterface $formulas,
        private readonly EntityFormulaGatewayInterface $entityFormulas,
        private readonly RelationGatewayInterface $relations,
        private readonly DefaultRolePermissionGatewayInterface $defaultRolePermissions,
        private readonly MenuGatewayInterface $menu,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    /**
     * Provisions an empty table with system columns only, gated by
     * is_ready until information_schema confirms it exists (docs/10 §4
     * "Crear entidad"). Also seeds `entity_type` - the exact use that
     * catalog table was built for (database/schema.sql §1).
     */
    public function createEntity(
        string $name,
        string $tableName,
        bool $supportsOwnScope,
        bool $supportsTeamScope,
    ): void {
        // docs/10 bug fix: el chequeo contra entity_definition (la fuente de
        // verdad siempre fresca, nunca cacheada) va PRIMERO. Antes de que
        // invalidate() existiera esto no importaba - entities->has() de mas
        // abajo evaluaba una cache que jamas se actualizaba sola, asi que un
        // $name que YA era una entidad de base de datos (creada por una
        // llamada anterior a este mismo createEntity(), por ejemplo) igual
        // devolvia has()=false y caia en el chequeo de abajo con el mensaje
        // correcto. Invalidando la cache al final de este metodo (ver el
        // final), has() vuelve a ser fiable - pero entonces, si el chequeo de
        // EntityRegistry fuera primero, dispararia el mensaje ("ya existe
        // como entidad de código") para un nombre que en realidad es una
        // entidad de BASE DE DATOS - enganoso. En este orden, el caso mas
        // comun (duplicado contra la base) sale primero con el mensaje
        // correcto, y solo si no es eso se pregunta si el nombre choca con
        // EntityRegistry.
        if ($this->schema->findEntityDefinitionByName($name) !== null) {
            throw new \LogicException(sprintf('An entity named "%s" already exists.', $name));
        }

        if ($this->entities->has($name)) {
            throw new \LogicException(sprintf(
                '"%s" ya existe como entidad de código (EntityRegistry) - no se puede crear otra con ese '
                . 'nombre. Si lo que buscás es agregarle campos, usá enableCustomization() en vez de createEntity().',
                $name,
            ));
        }

        $id = $this->ids->generate();

        // DDL primero, metadata despues - mismo motivo que addField() mas
        // abajo: un CREATE TABLE que falla (nombre de tabla invalido para
        // el motor, disco lleno, lo que sea) no debe dejar una fila de
        // entity_definition/entity_type huerfana bloqueando reintentos con
        // el mismo nombre para siempre.
        $this->schema->createEntityTable($tableName, $supportsOwnScope);

        $this->verifySystemColumns($tableName, $supportsOwnScope);

        $this->schema->insertEntityDefinition($id, $name, $tableName, $supportsOwnScope, $supportsTeamScope);
        $this->schema->insertEntityTypeCatalogRow($name);

        // docs/23: sin esto, una entidad nueva nace con SOLO columnas de
        // sistema (id/created_at/modified_at/.../deleted) - ninguna de
        // ellas entra en Layout::listFields (DbEntityMetaProvider::toMeta()
        // arma el listado a partir de los campos de NEGOCIO, ver esa
        // clase), así que el listado quedaba sin nada que mostrar salvo la
        // columna de acciones. `name`/`detail` son campos de negocio
        // comunes a cualquier entidad - se provisionan igual que
        // addField() los provisionaría a mano (misma provisionField(),
        // DDL primero), así que ya aparecen en el listado y el detalle sin
        // tocar Layout ni ninguna plantilla: DbEntityMetaProvider deriva
        // el layout de field_definition automáticamente. Los dos quedan
        // anulables: 'detail' (Text) no puede ser NOT NULL en absoluto
        // (addField() mismo lo rechaza, MySQL no admite DEFAULT en TEXT), y
        // 'name' anulable evita inventar un default arbitrario para un
        // campo que es, por naturaleza, distinto en cada fila.
        $this->provisionField($name, 'name', 'name', FieldType::String, nullable: true, defaultValue: null, isPersonalData: false);
        $this->provisionField($name, 'detail', 'detail', FieldType::Text, nullable: true, defaultValue: null, isPersonalData: false);

        $this->schema->markEntityReady($id);

        // docs/22: sin esto, la entidad recién creada nace sin ninguna
        // fila en xplaya_role_permission - "sin establecer deniega"
        // (docs/09) se aplica también acá, así que ni el rol marcado como
        // administrador podría usarla hasta que alguien insertara permisos
        // a mano (lo que pasó con "pqr"). Corre DESPUÉS de markEntityReady():
        // si esto fallara, mejor una entidad ready pero sin accesos
        // automáticos (arreglable desde Roles) que una entidad a medio
        // crear por un error en un paso que ni siquiera toca su DDL.
        foreach ($this->defaultRolePermissions->findRoleIdsGrantingFullAccessByDefault() as $roleId) {
            $this->defaultRolePermissions->grantFullEntityAccess($roleId, $name);
        }

        // docs/28: sin esto, una entidad creada por el Entity Manager no
        // aparece en ningun lado de la navegacion - hay que conocer la URL
        // a mano para llegar a ella. Mismo espiritu que los dos pasos de
        // arriba (docs/22, docs/23): nace usable de una, visible, al final
        // del nivel superior del menu (un administrador la puede mover a
        // un grupo o esconder despues desde /admin/menu).
        $this->menu->appendEntityItem($name);

        // docs/10 bug fix: sin esto, el has() de mas arriba (evaluado ANTES
        // de que la entidad existiera, a proposito) dejaba memoizada esa
        // foto vieja para el resto del request/test - cualquier has()/get()
        // posterior sobre $name seguia viendo la entidad como inexistente
        // aunque la fila ya estuviera en la base (ver
        // CompositeEntityMetaProvider::invalidate()).
        $this->entities->invalidate();
    }

    /**
     * Opens a CODE-defined entity (EntityRegistry - Account, Contact,
     * Task, User, Team, Role) up to addField() (docs/18). Unlike
     * createEntity(), the table already exists with its system columns
     * already in place, so this never runs CREATE TABLE and never touches
     * xplaya_entity_type (already seeded for these six names by
     * database/schema.sql §1 - inserting again would violate its
     * PRIMARY KEY(name)). It only anchors a row so addField() has an
     * entity_definition_id to hang field_definition rows off of.
     *
     * The table name and scope flags are read from EntityMeta rather than
     * accepted as parameters, on purpose - they are not a NEW fact an
     * administrator is asserting, they are what EntityRegistry already
     * says about this entity, and repeating them by hand here would be
     * one more place they could drift out of sync with code.
     */
    public function enableCustomization(string $name): void
    {
        if (!$this->entities->has($name)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $name));
        }

        if ($this->schema->findEntityDefinitionByName($name) !== null) {
            throw new \LogicException(sprintf('"%s" is already customizable (or already a managed entity).', $name));
        }

        $meta = $this->entities->get($name);
        $id = $this->ids->generate();

        $this->schema->insertEntityDefinition(
            $id,
            $name,
            $this->naming->logical($meta->table),
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
        );
        $this->schema->markEntityReady($id);
    }

    /**
     * Toggles is_customizable without touching a single field_definition
     * row (docs/18) - turning it off blocks FUTURE addField() calls, it
     * never deprecates or removes fields already added. Works on either
     * kind of managed entity: one createEntity() made from scratch, or one
     * enableCustomization() opened up - both have a row to flip.
     */
    public function setCustomizable(string $name, bool $isCustomizable): void
    {
        $entity = $this->schema->findEntityDefinitionByName($name)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $name));

        $this->schema->setEntityCustomizable($entity['id'], $isCustomizable);
    }

    /**
     * Adds a field, only when it classifies as instant (docs/10 §2):
     * nullable, or NOT NULL with an explicit default. Anything else is
     * rejected outright - there is no queue in this phase to send it to.
     */
    public function addField(
        string $entityName,
        string $logicalName,
        string $columnName,
        FieldType $type,
        bool $nullable,
        ?string $defaultValue = null,
        bool $isPersonalData = false,
    ): void {
        if (in_array($type, self::UNSUPPORTED_FIELD_TYPES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'FieldType::%s is not supported by this phase of SchemaSynchronizer (docs/10 §7).',
                $type->name,
            ));
        }

        // TEXT/BLOB/GEOMETRY/JSON columns cannot carry a DEFAULT other than
        // NULL in MySQL/MariaDB (error 1101) - this is a real, unconditional
        // restriction of those column types, not a quirk of one server
        // version. FieldType::Text maps to TEXT (SchemaGateway::sqlTypeFor()),
        // so a non-null default for it can never reach addColumn()'s
        // ALTER TABLE without failing. Checked before the generic NOT NULL
        // rule below so a Text + NOT NULL combination gets one message that
        // explains WHY it can never be satisfied, not the generic one.
        if ($type === FieldType::Text && !$nullable) {
            throw new \InvalidArgumentException(
                'Un campo "Texto largo" no puede ser NOT NULL: MySQL/MariaDB no admite un DEFAULT '
                . '(salvo NULL) en columnas TEXT, así que nunca podría cumplir el invariante '
                . '"NOT NULL necesita un default explícito" de más abajo (docs/10 §2). Dejalo '
                . 'anulable, o usá "Texto corto" si el campo tiene que ser obligatorio.',
            );
        }

        if ($type === FieldType::Text && $defaultValue !== null) {
            throw new \InvalidArgumentException(
                'Un campo "Texto largo" no puede tener un valor por defecto: MySQL/MariaDB no '
                . 'admite DEFAULT (salvo NULL) en columnas TEXT. Dejá el valor por defecto vacío.',
            );
        }

        if (!$nullable && $defaultValue === null) {
            throw new \InvalidArgumentException(
                'A NOT NULL field needs an explicit default - MariaDB fills silence with implicit '
                . 'values (empty string, zero) instead of stopping you (docs/10 §2 "Una corrección a la premisa").',
            );
        }

        $this->provisionField($entityName, $logicalName, $columnName, $type, $nullable, $defaultValue, $isPersonalData);
    }

    /**
     * Shared DDL-first field provisioning: runs the ALTER TABLE, verifies
     * it against information_schema, then writes field_definition - in
     * that order, on purpose (docs/10 §2, see the comment this method was
     * extracted from). addField() is the public, validated entry point
     * for an administrator adding an ordinary field; createRelation()
     * (docs/20) also calls this directly to provision a relation's FK
     * column, which needs FieldType::Id - a type addField() itself
     * refuses via UNSUPPORTED_FIELD_TYPES. That gate exists for
     * admin-chosen field types on the public path, not for the FK
     * columns this class generates internally for a relation.
     *
     * Every check addField() already runs before reaching this point
     * (entity exists, is customizable, no logical/physical name
     * collision) is assumed to already have happened - this method does
     * no validation of its own beyond what SchemaGatewayInterface itself
     * enforces via addColumn()/verifyColumn().
     *
     * @return string The new field's id.
     */
    private function provisionField(
        string $entityName,
        string $logicalName,
        string $columnName,
        FieldType $type,
        bool $nullable,
        ?string $defaultValue,
        bool $isPersonalData,
    ): string {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        if (!$entity['isCustomizable']) {
            throw new \LogicException(sprintf(
                '"%s" no acepta campos nuevos por ahora - la personalización está deshabilitada '
                . '(docs/18). Un administrador puede volver a habilitarla desde /admin/schema.',
                $entityName,
            ));
        }

        if ($this->schema->fieldExists($entity['id'], $logicalName)) {
            throw new \LogicException(sprintf('Field "%s" already exists on "%s".', $logicalName, $entityName));
        }

        // Chequeo aparte de fieldExists(): ese busca por NOMBRE LOGICO en
        // field_definition, este busca la COLUMNA FISICA directo contra
        // information_schema (describeColumns(), la misma fuente que ya
        // usa verifyColumn() despues del DDL) - las dos cosas pueden
        // divergir. Dos campos lógicos distintos pueden apuntar por error
        // a la misma columna física (este caso), o una columna física
        // puede existir sin que field_definition la conozca (un resabio de
        // antes de que addField() corriera el DDL primero). Sin este
        // chequeo, el error de MySQL ("Duplicate column name") llegaba
        // crudo hasta el usuario en vez de un mensaje que explique qué
        // pasó.
        if (isset($this->schema->describeColumns($entity['tableName'])[$columnName])) {
            throw new \LogicException(sprintf(
                'La columna física "%s" ya existe en la tabla de "%s" - probablemente de otro campo. '
                . 'Elegí un nombre de columna distinto.',
                $columnName,
                $entityName,
            ));
        }

        $fieldId = $this->ids->generate();

        // DDL primero, metadata despues - a proposito, en ese orden. Antes
        // era al reves, y un ALTER TABLE que fallara (el error 1101 de mas
        // arriba, o cualquier otro) dejaba una fila en field_definition sin
        // columna fisica atras: is_ready se queda en 0, pero fieldExists()
        // no distingue eso de un campo real, asi que bloqueaba cualquier
        // reintento con el mismo nombre para siempre, sin forma de
        // recuperarse salvo borrar la fila a mano. Corriendo addColumn()
        // primero, una falla de DDL no deja ningun rastro en field_definition
        // - todo o nada, el mismo criterio que ya usa RowMapper::toColumns()
        // y applyComputedFields() (docs/19) para las escrituras de negocio.
        $this->schema->addColumn($entity['tableName'], $columnName, $type, $nullable, $defaultValue);

        $this->verifyColumn($entity['tableName'], $columnName, $nullable);

        $this->schema->insertFieldDefinition(
            $fieldId,
            $entity['id'],
            $logicalName,
            $columnName,
            $type,
            $nullable,
            $defaultValue,
            $isPersonalData,
        );

        $this->schema->markFieldReady($fieldId);

        // docs/10 bug fix: un campo nuevo (via addField() o el FK que
        // createRelation() provisiona) cambia lo que EntityMeta trae para
        // $entityName - sin invalidar, un get()/has() posterior en el mismo
        // request/test seguia viendo la version de ANTES de este campo.
        $this->entities->invalidate();

        return $fieldId;
    }

    /**
     * Declares a One-to-Many/Many-to-One relationship between two
     * entities (docs/20) - the only relation shape this phase supports,
     * naming it the way EspoCRM's Entity Manager does for the same
     * concept (https://docs.espocrm.com/administration/entity-manager/#relationships).
     * $manyEntity is the side that gets the FK column (e.g. 'Contact' in
     * "Account tiene muchos Contact"); $oneEntity is the side referenced
     * by it ('Account'). Deliberately administer-only for now: this
     * creates the FK field and the metadata that lets related() (docs/19)
     * and a future picker/panel UI resolve the relation, but builds no
     * picker or panel of its own yet - and, per docs/20, refuses a
     * self-relation and a second relation between the same pair of
     * entities (in either direction).
     *
     * Reuses provisionField() directly - the exact DDL-first machinery
     * addField() itself uses - with FieldType::Id, which addField()'s own
     * public gate refuses (that type is normally reserved for the
     * synthesized primary key). The FK field's logical name always
     * follows "{belongsToRelationName}Id", the same string convention
     * SymfonyFormulaEvaluator::resolveRelated() already relies on for
     * code-defined BelongsTo relations (docs/19) - so related() works
     * identically for a relation created here, with no change to the
     * evaluator.
     */
    public function createRelation(
        string $manyEntity,
        string $oneEntity,
        string $belongsToRelationName,
        string $hasManyRelationName,
        string $fkColumnName,
    ): void {
        if ($manyEntity === $oneEntity) {
            throw new \InvalidArgumentException(
                'Una entidad no puede relacionarse consigo misma en esta fase (docs/20) - las '
                . 'self-relations quedan fuera de alcance.',
            );
        }

        if (!$this->entities->has($manyEntity)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $manyEntity));
        }

        if (!$this->entities->has($oneEntity)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $oneEntity));
        }

        if (trim($belongsToRelationName) === '' || trim($hasManyRelationName) === '') {
            throw new \InvalidArgumentException('Los dos nombres de relación son obligatorios.');
        }

        // Docs/20 "caso simple primero": una sola relación por par de
        // entidades, sin importar la dirección - existsBetween() chequea
        // las dos.
        if ($this->relations->existsBetween($manyEntity, $oneEntity)) {
            throw new \LogicException(sprintf(
                'Ya existe una relación entre "%s" y "%s" - por ahora esta fase permite una sola '
                . 'relación por par de entidades (docs/20).',
                $manyEntity,
                $oneEntity,
            ));
        }

        $manyMeta = $this->entities->get($manyEntity);
        $oneMeta = $this->entities->get($oneEntity);

        if ($manyMeta->relation($belongsToRelationName) !== null || $manyMeta->fieldByLogicalName($belongsToRelationName) !== null) {
            throw new \LogicException(sprintf(
                '"%s" ya tiene un campo o relación llamado "%s".',
                $manyEntity,
                $belongsToRelationName,
            ));
        }

        if ($oneMeta->relation($hasManyRelationName) !== null || $oneMeta->fieldByLogicalName($hasManyRelationName) !== null) {
            throw new \LogicException(sprintf(
                '"%s" ya tiene un campo o relación llamado "%s".',
                $oneEntity,
                $hasManyRelationName,
            ));
        }

        // provisionField() hace su propio chequeo de colisión lógica/física
        // (fieldExists() + describeColumns()) sobre "{belongsToRelationName}Id"
        // y $fkColumnName - no hace falta repetirlo acá.
        $this->provisionField(
            $manyEntity,
            $belongsToRelationName . 'Id',
            $fkColumnName,
            FieldType::Id,
            nullable: true,
            defaultValue: null,
            isPersonalData: false,
        );

        $this->relations->insert(
            $this->ids->generate(),
            $manyEntity,
            $oneEntity,
            $belongsToRelationName,
            $hasManyRelationName,
            $fkColumnName,
        );

        // docs/10 bug fix: provisionField() de mas arriba ya invalido por el
        // campo FK, pero la relacion en si (lo que agrega esta llamada) es
        // otra pieza de lo que all() arma - invalidar de nuevo aca es barato
        // (invalidate() es idempotente) y hace que la garantia no dependa
        // del orden interno de este metodo.
        $this->entities->invalidate();
    }

    /**
     * "Expand": creates the new field alongside the old one (instant - it
     * is a plain nullable ADD COLUMN) and kicks off the backfill as an
     * async job (docs/10 §8). Returns the job id; the caller polls it
     * (there is no UI) and, once it reaches `applied`, calls
     * contractFieldTypeChange() - a separate, deliberate step, never
     * automatic (docs/10 §4 "la contracción la confirma el administrador").
     *
     * The whole call is wrapped in a real Symfony Lock (docs/10 §6): two
     * administrators on the same instance cannot both be mid-way through a
     * schema change at once. If the lock is already held, this throws
     * immediately rather than waiting - the caller is expected to retry,
     * not to block a request.
     */
    public function changeFieldType(
        string $entityName,
        string $oldLogicalName,
        string $newLogicalName,
        string $newColumnName,
        FieldType $newType,
    ): string {
        if (!$this->lock->acquire(self::LOCK_RESOURCE, self::LOCK_TTL_SECONDS)) {
            throw new \RuntimeException(
                'Another schema operation is already in progress on this instance (docs/10 §6) - retry shortly.',
            );
        }

        try {
            return $this->doChangeFieldType($entityName, $oldLogicalName, $newLogicalName, $newColumnName, $newType);
        } finally {
            $this->lock->release(self::LOCK_RESOURCE);
        }
    }

    private function doChangeFieldType(
        string $entityName,
        string $oldLogicalName,
        string $newLogicalName,
        string $newColumnName,
        FieldType $newType,
    ): string {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        $oldField = $this->schema->findFieldDefinition($entity['id'], $oldLogicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $oldLogicalName, $entityName));

        if ($oldField['deprecated']) {
            throw new \LogicException(sprintf(
                'Field "%s" on "%s" is already deprecated - its type cannot be changed again.',
                $oldLogicalName,
                $entityName,
            ));
        }

        $oldType = FieldType::from($oldField['type']);
        $allowedTargets = self::SUPPORTED_TYPE_TRANSITIONS[$oldType->name] ?? [];
        if (!in_array($newType, $allowedTargets, true)) {
            throw new \InvalidArgumentException(sprintf(
                'FieldType::%s -> FieldType::%s is not a supported conversion in this phase (docs/10 §8). '
                . 'Only conversions where CAST() cannot fail or lose data ambiguously are allowed.',
                $oldType->name,
                $newType->name,
            ));
        }

        if ($this->schema->fieldExists($entity['id'], $newLogicalName)) {
            throw new \LogicException(sprintf('Field "%s" already exists on "%s".', $newLogicalName, $entityName));
        }

        // The new field is always nullable while it is being backfilled -
        // a NOT NULL result is future work (docs/10 §8), same restraint
        // addField() already takes with unsupported field types.
        $newFieldId = $this->ids->generate();
        $this->schema->insertFieldDefinition(
            $newFieldId,
            $entity['id'],
            $newLogicalName,
            $newColumnName,
            $newType,
            nullable: true,
            defaultValue: null,
            isPersonalData: false,
        );
        $this->schema->addColumn($entity['tableName'], $newColumnName, $newType, nullable: true, defaultValue: null);
        $this->verifyColumn($entity['tableName'], $newColumnName, expectedNullable: true);

        $rowsTotal = $this->schema->countRows($entity['tableName']);

        $jobId = $this->ids->generate();
        $this->schema->insertSchemaJob($jobId, $entity['id'], $oldField['id'], $newFieldId, $rowsTotal);

        $this->dispatcher->dispatchBackfillBatch($jobId);

        return $jobId;
    }

    /**
     * Whether this entity has a row in xplaya_entity_definition - i.e.
     * whether addField()/changeFieldType() can ever succeed on it. True
     * for anything createEntity() made from scratch, and, since docs/18,
     * also for a hand-written entity (Account, Contact, Task, User, Team,
     * Role - EntityRegistry, docs/04) an administrator opened up with
     * enableCustomization(). The Http layer uses this to explain the
     * "No entity named ... exists" exception BEFORE a request hits it,
     * instead of only after a full form submission.
     */
    public function isManaged(string $entityName): bool
    {
        return $this->schema->findEntityDefinitionByName($entityName) !== null;
    }

    /** null when not managed at all - distinct from false (docs/18). */
    public function isCustomizable(string $entityName): ?bool
    {
        return $this->schema->findEntityDefinitionByName($entityName)['isCustomizable'] ?? null;
    }

    /**
     * Sets, replaces or clears an entity's computed-field script(s), one
     * event at a time or both together (docs/19). Unlike field-level
     * schema changes, this works for ANY entity EntityMetaProviderInterface
     * recognizes - code-defined or DB-defined, managed/customizable or
     * not (xplaya_entity_formula is deliberately independent of
     * xplaya_entity_definition, docs/19 §1) - because a computed-field
     * script only ever touches fields that already exist, it never adds
     * one.
     *
     * Each non-null script is validated in full (FormulaEvaluatorInterface::
     * validate() - every "campo: expresión" line) BEFORE anything is
     * persisted, so a typo or a bad field reference is caught the moment
     * an administrator saves, not the first time a record triggers it.
     */
    public function setEntityFormulas(string $entityName, ?string $formulaOnCreate, ?string $formulaOnUpdate): void
    {
        if (!$this->entities->has($entityName)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));
        }

        $meta = $this->entities->get($entityName);

        if ($formulaOnCreate !== null) {
            $this->formulas->validate($formulaOnCreate, $meta);
        }
        if ($formulaOnUpdate !== null) {
            $this->formulas->validate($formulaOnUpdate, $meta);
        }

        $this->entityFormulas->setFormulas($entityName, $formulaOnCreate, $formulaOnUpdate);

        // docs/10 bug fix: formulaOnCreate/formulaOnUpdate viajan dentro de
        // EntityMeta (CompositeEntityMetaProvider::withFormulas()) - sin
        // invalidar, un get() posterior en el mismo request/test seguia sin
        // ver la formula recien guardada.
        $this->entities->invalidate();
    }

    /**
     * Read-only lookup for the console (there is no UI): lets an
     * administrator check a job's progress before deciding to contract it,
     * or to see why it failed.
     */
    public function jobStatus(string $jobId): SchemaJob
    {
        return $this->schema->findSchemaJob($jobId)
            ?? throw new \LogicException(sprintf('No schema job "%s" exists.', $jobId));
    }

    /**
     * "Contract": the old field is retired - its column and data stay,
     * it simply stops being served (FieldVisibility::Deprecated, docs/04
     * §3). Deliberately a second call, never triggered automatically when
     * the backfill finishes (docs/10 §4).
     */
    public function contractFieldTypeChange(string $jobId): void
    {
        $job = $this->schema->findSchemaJob($jobId)
            ?? throw new \LogicException(sprintf('No schema job "%s" exists.', $jobId));

        if ($job->status() !== SchemaJobStatus::Applied) {
            throw new \LogicException(sprintf(
                'Schema job "%s" is "%s", not "applied" - the backfill has to finish before the old '
                . 'field can be retired (docs/10 §4).',
                $jobId,
                $job->getStatus(),
            ));
        }

        $this->schema->markFieldDeprecated($job->oldFieldDefinitionId);

        // docs/10 bug fix: "deprecated" es parte de la visibilidad que
        // EntityMeta expone (deprecatedFields()/layout) - sin invalidar, un
        // get() posterior en el mismo request/test seguia mostrando el campo
        // viejo como si nada.
        $this->entities->invalidate();
    }

    private function verifySystemColumns(string $tableName, bool $supportsOwnScope): void
    {
        $columns = $this->schema->describeColumns($tableName);

        $expected = ['id', 'created_at', 'modified_at', 'created_by_id', 'modified_by_id', 'deleted'];
        if ($supportsOwnScope) {
            $expected[] = 'assigned_user_id';
        }

        foreach ($expected as $column) {
            if (!isset($columns[$column])) {
                throw new \RuntimeException(sprintf(
                    'CREATE TABLE for "%s" did not produce the expected column "%s", verified against '
                    . 'information_schema (docs/10 §1) - the definition stays not-ready.',
                    $tableName,
                    $column,
                ));
            }
        }
    }

    private function verifyColumn(string $tableName, string $columnName, bool $expectedNullable): void
    {
        $columns = $this->schema->describeColumns($tableName);

        if (!isset($columns[$columnName])) {
            throw new \RuntimeException(sprintf(
                'ADD COLUMN "%s" on "%s" did not take effect, verified against information_schema '
                . '(docs/10 §1) - the field stays not-ready.',
                $columnName,
                $tableName,
            ));
        }

        if ($columns[$columnName]['nullable'] !== $expectedNullable) {
            throw new \RuntimeException(sprintf(
                'Column "%s" on "%s" has nullable=%s, expected %s.',
                $columnName,
                $tableName,
                $columns[$columnName]['nullable'] ? 'true' : 'false',
                $expectedNullable ? 'true' : 'false',
            ));
        }
    }
}
