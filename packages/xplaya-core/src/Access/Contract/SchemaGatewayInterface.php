<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\LinkTemplate;
use Xplaya\Core\Access\SchemaJob;

/**
 * What Admin\SchemaSynchronizer needs to create an entity, add an instant
 * field, and change a field's type via expand-and-contract: write the
 * definition tables, run the DDL, verify against
 * information_schema, and track the async backfill job. Lives in
 * Access/Contract for the same Security/Infrastructure isolation reason as
 * PermissionGatewayInterface and EntityDefinitionGatewayInterface.
 *
 * Every method here takes structured values, never a fragment of SQL - the
 * implementation decides column types and quoting, so SchemaSynchronizer
 * stays as free of SQL as ScopeResolver or FieldSecurity are.
 */
interface SchemaGatewayInterface
{
    /** @return array{id: string, tableName: string, supportsOwnScope: bool, supportsTeamScope: bool, isCustomizable: bool, editableByDefault: bool, recordsHistory: bool}|null */
    public function findEntityDefinitionByName(string $name): ?array;

    /** @return array{id: string, name: string, tableName: string}|null */
    public function findEntityDefinitionById(string $id): ?array;

    public function insertEntityDefinition(
        string $id,
        string $name,
        string $tableName,
        bool $supportsOwnScope,
        bool $supportsTeamScope,
        bool $editableByDefault = false,
    ): void;

    /**
     * Adds the row to `entity_type` that role_permission /
     * role_permission_field reference - the exact use this catalog table
     * was seeded for (database/schema.sql §1).
     */
    public function insertEntityTypeCatalogRow(string $name): void;

    public function markEntityReady(string $id): void;

    /**
     * Toggles is_customizable - the only writer. false blocks
     * addField() from now on without touching fields already added; it
     * never runs DDL and never deletes a field_definition row.
     */
    public function setEntityCustomizable(string $entityDefinitionId, bool $isCustomizable): void;

    /**
     * (B039) Toggles edit_by_default - el único writer. No tiene efecto
     * sobre una entidad de código (Schema\Definition\*Definition): para
     * esas, CompositeEntityMetaProvider descarta el EntityMeta sintetizado
     * a partir de esta fila cuando el nombre choca con EntityRegistry (ver
     * su docblock), así que solo EntityDefinition::editableByDefault() en
     * código decide para ellas - esto es solo para una entidad del Entity
     * Manager.
     */
    public function setEntityEditableByDefault(string $entityDefinitionId, bool $editableByDefault): void;

    /**
     * Activa o apaga el historial de actividad de una entidad del Entity
     * Manager (columna records_history). Como edit_by_default, no rige para
     * una entidad de código: ahí decide EntityDefinition::recordsHistory().
     */
    public function setEntityRecordsHistory(string $entityDefinitionId, bool $recordsHistory): void;

    /**
     * Cambia los dos alcances de una entidad del Entity Manager (columnas
     * supports_own_scope y supports_team_scope). Solo toca la fila: agregar la
     * columna assigned_user_id que el alcance "own" necesita es aparte
     * (addColumn()).
     */
    /**
     * Guarda lo que el administrador eligio para una entidad DE CODIGO
     * (null = seguir a la clase) en las columnas edit_by_default_override y
     * records_history_override.
     */
    public function setEntityCodeOverrides(string $entityDefinitionId, ?bool $editableByDefault, ?bool $recordsHistory): void;

    public function setEntityScope(string $entityDefinitionId, bool $supportsOwnScope, bool $supportsTeamScope): void;

    /**
     * Soft-deletes an entity definition (CLAUDE.md regla 9: `deleted = 1`,
     * nunca DELETE) - the physical table and every row in it are left
     * untouched, only entity_definition stops reporting it as alive (every
     * read query here already filters `deleted = 0`). Never touches
     * xplaya_relation_definition rows that still reference this entity -
     * decisión explícita de Cristian: sin cascada, sin bloqueo.
     * Nunca se llama sobre una entidad de EntityRegistry -
     * Admin\SchemaSynchronizer::deleteEntity() lo rechaza antes de llegar
     * acá.
     */
    public function deleteEntityDefinition(string $id): void;

    /**
     * CREATE TABLE with system columns only - id, timestamps, audit ids,
     * deleted, and assignedUserId when $supportsOwnScope.
     */
    public function createEntityTable(string $tableName, bool $supportsOwnScope): void;

    /**
     * CREATE TABLE for a brand-new dedicated ManyToMany junction table
     * (B004, Admin\SchemaSynchronizer::createManyToManyRelation()) - a
     * fixed shape modeled on the historical `account_contact` table
     * (database/schema.sql §6): surrogate BIGINT id, the two entity-id
     * columns (VARCHAR(24), named by Access\Meta\JunctionNaming::columnFor()
     * - never admin-chosen, unlike a BelongsTo/HasMany's $fkColumn), a
     * unique key on the pair, a plain index per side, and `deleted`.
     * Deliberately does NOT add a descriptive extra column the way
     * `account_contact.role` does - that was specific to that one
     * historical relationship, never part of the generic mechanism this
     * method exists for.
     */
    public function createJunctionTable(string $tableName, string $columnA, string $columnB): void;

    /** @return array<string, array{nullable: bool}> Keyed by physical column name - what information_schema actually has, for verification. */
    public function describeColumns(string $tableName): array;

    public function fieldExists(string $entityDefinitionId, string $logicalName): bool;

    /** Whether a SOFT-DELETED field_definition row already holds this logical name - the unique key covers deleted rows too, so such a name can never be inserted again. */
    public function deletedFieldExists(string $entityDefinitionId, string $logicalName): bool;

    /** @return array{id: string, logicalName: string, columnName: string, type: string, nullable: bool, isPersonalData: bool, deprecated: bool, defaultValue: ?string, required: bool, requiredDefault: ?string, enumSourceEntity: ?string, helpText: ?string, defaultExpression: ?string, readOnly: bool, validationPattern: ?string}|null */
    /**
     * Replaces the columns of a matrix field (metadata only).
     *
     * @param list<\Xplaya\Core\Access\Meta\MatrixColumn> $columns
     */
    public function updateMatrixColumns(string $id, array $columns): void;

    public function findFieldDefinition(string $entityDefinitionId, string $logicalName): ?array;

    /** @return array<int, string> Logical names of every non-deleted field_definition row for this entity - the schema-managed fields editField()/deleteField() can act on, as opposed to a field hardcoded in a *Definition class or a system column, neither of which ever has a field_definition row. */
    public function fieldLogicalNames(string $entityDefinitionId): array;

    /** @return array{id: string, entityDefinitionId: string, logicalName: string, columnName: string, type: string, nullable: bool, deprecated: bool, required: bool, requiredDefault: ?string}|null */
    public function findFieldDefinitionById(string $id): ?array;

    public function insertFieldDefinition(
        string $id,
        string $entityDefinitionId,
        string $logicalName,
        string $columnName,
        FieldType $type,
        bool $nullable,
        ?string $defaultValue,
        bool $isPersonalData,
        ?FieldFormat $format = null,
        ?LinkTemplate $linkTemplate = null,
        ?string $validationPattern = null,
        ?string $helpText = null,
        ?DatePrecision $datePrecision = null,
        array $matrixColumns = [],
        bool $matrixActions = false,
    ): void;

    /**
     * ALTER TABLE ... ADD UNIQUE KEY on a single existing column (B005,
     * Admin\SchemaSynchronizer::createOneToOneRelation()) - the one thing
     * a OneToOne relation needs that a ManyToOne doesn't: the FK column is
     * provisioned exactly like any BelongsTo's (provisionField(), nullable
     * so the relation stays optional), then this adds the UNIQUE
     * constraint on top, as a second, separate ALTER TABLE - same
     * two-step reasoning as addColumn() followed by insertFieldDefinition()
     * in provisionField(): DDL first, and if the UNIQUE add fails (a
     * duplicate value already sitting in that column, in the impossible
     * case it was provisioned before this call), no relation_definition
     * row was written yet, nothing to clean up. NULL values never collide
     * under MySQL/MariaDB's UNIQUE semantics (each NULL is distinct), so a
     * OneToOne relation with no row pointing at a given "one" record is
     * completely normal, not a constraint violation waiting to happen.
     *
     * With $withDeleted the key covers (column, deleted) instead: a deleted
     * row no longer holds the value, so a new record can reuse it (autonumber
     * folios).
     */
    public function addUniqueKey(string $tableName, string $columnName, bool $withDeleted = false): void;

    /** ALTER TABLE ... ADD COLUMN, always the instant shape - nullable, or NOT NULL with an explicit default. */
    public function addColumn(
        string $tableName,
        string $columnName,
        FieldType $type,
        bool $nullable,
        ?string $defaultValue,
    ): void;

    public function markFieldReady(string $id): void;

    /** The old field's column and data stay - it just stops being served. */
    public function markFieldDeprecated(string $fieldDefinitionId): void;

    /**
     * Soft-deletes a field definition (regla 9) - same as
     * deleteEntityDefinition(), the physical column and its data stay
     * exactly as they are. Works on any field ever added through
     * insertFieldDefinition(), including a relation's FK column - deleting
     * that field never touches the xplaya_relation_definition row that
     * still names it (misma decisión "sin cascada").
     */
    public function deleteFieldDefinition(string $id): void;

    /**
     * Updates the things a field may still change after creation
     * - regla 11 keeps the logical name and the type frozen
     * forever, for anyone. $nullable here only writes the metadata row;
     * modifyColumn() below is what actually relaxes the column, and the
     * only caller (SchemaSynchronizer::editField()) always runs it first
     * whenever $nullable or $defaultValue actually differ from what is
     * already there. $helpText (B044) is pure cosmetic metadata - unlike
     * the other three, it never has a DDL counterpart to keep in sync.
     */
    public function updateFieldDefinition(
        string $id,
        ?string $defaultValue,
        bool $isPersonalData,
        bool $nullable,
        ?string $helpText = null,
    ): void;

    /**
     * Escribe "Requerido" (regla de negocio) y su valor de respaldo -
     * metadata pura, cero relación con nullable/defaultValue/DDL. Nunca
     * corre ALTER TABLE ni toca information_schema: a diferencia de
     * updateFieldDefinition() (que existe para que la fila de metadata
     * describa lo que la columna física ya es), esta escritura puede
     * dejar "Requerido" en true sobre una columna que en la base sigue
     * siendo anulable - la obligatoriedad se hace cumplir en la capa de
     * Modelo (RowMapper::toColumns()), no en la base de datos, así que
     * $requiredDefault nunca se valida contra FieldFormat ni contra el
     * catálogo de un Enum: es un valor de respaldo de negocio, no un
     * DEFAULT de columna, y puede usarse incluso en tipos que jamás
     * podrían tener un DEFAULT real (Texto largo, Lista).
     */
    public function updateFieldRequired(string $id, bool $required, ?string $requiredDefault): void;

    /**
     * Escribe la expresión del valor por defecto de un campo (null la
     * quita) - metadata pura, igual que updateFieldRequired(): nunca corre
     * ALTER TABLE.
     */
    public function updateFieldDefaultExpression(string $id, ?string $expression): void;

    /**
     * Escribe el patrón de validación (expresión regular sin delimitadores)
     * de un campo de texto; null lo quita. Metadata pura: nunca corre ALTER
     * TABLE ni revisa los datos ya guardados.
     */
    public function updateFieldValidationPattern(string $id, ?string $pattern): void;

    /**
     * Marca o desmarca un campo como "solo lectura" para las personas y las
     * integraciones externas - metadata pura, nunca corre ALTER TABLE.
     */
    public function updateFieldReadOnly(string $id, bool $readOnly): void;

    /**
     * Escribe el nombre de la entidad fuente de un campo Lista (B034,
     * FieldDefinition::$enumSourceEntity) - metadata pura, igual que
     * updateFieldRequired(): nunca corre ALTER TABLE ni toca
     * information_schema, la columna del campo sigue siendo el mismo
     * VARCHAR(100) de siempre para FieldType::Enum. null vuelve al
     * catálogo estático de xplaya_field_enum_value (ver el comentario de
     * esa columna en database/schema.sql).
     */
    public function updateFieldEnumSourceEntity(string $id, ?string $sourceEntity): void;

    /**
     * Escribe el campo de respuesta de un campo de botones de acción
     * (FieldDefinition::$actionsTarget) - metadata pura, nunca toca la
     * columna física. null lo vuelve un campo Lista común.
     */
    public function updateFieldActionsTarget(string $id, ?string $target): void;

    /**
     * ALTER TABLE ... MODIFY COLUMN - restates the column's full
     * definition to change its DEFAULT and/or relax it to NULL. $type is
     * always the field's own existing, immutable type (regla 11) - this
     * is never how a column's type changes (that stays
     * changeFieldType()'s expand-and-contract). Unlike
     * addColumn(), no ALGORITHM=INSTANT: MySQL/MariaDB do not guarantee
     * INSTANT for a nullability change, only for adding a column at the
     * end of the table.
     */
    public function modifyColumn(
        string $tableName,
        string $columnName,
        FieldType $type,
        bool $nullable,
        ?string $defaultValue,
    ): void;

    public function countRows(string $tableName): int;

    /**
     * Fills every currently-NULL value in this column with $value, in one
     * plain UPDATE - no per-row loop, no async job. The only caller is
     * SchemaSynchronizer::editField() when it tightens a field to NOT
     * NULL: it runs this BEFORE modifyColumn(), so the ALTER never has to
     * fail (or, worse, let MariaDB silently coerce a leftover NULL into an
     * implicit empty-string/zero). Deliberately not runBackfillBatch():
     * that one drives the async changeFieldType() job machinery (casting
     * into a brand-new column, batched and resumable) - this is a
     * same-type, synchronous fill of the field's own existing column,
     * consistent with editField()/addField() always being instant
     * operations, never a job.
     *
     * @return int How many rows were actually NULL and got filled.
     */
    public function backfillNullColumn(string $tableName, string $columnName, string $value): int;

    // ------------------------------------------------------------------
    // Cambio de tipo de un campo (expand-and-contract)
    // ------------------------------------------------------------------

    public function insertSchemaJob(
        string $id,
        string $entityDefinitionId,
        string $oldFieldDefinitionId,
        string $newFieldDefinitionId,
        ?int $rowsTotal,
    ): void;

    public function findSchemaJob(string $id): ?SchemaJob;

    /**
     * These three are the only way a job's status ever changes. Each one
     * runs the transition through the real
     * Symfony\Component\Workflow\StateMachine (Infrastructure/SchemaJobStateMachine)
     * before writing anything - applying "complete" to a job that is not
     * "running" throws, it never silently overwrites. SchemaSynchronizer
     * and the Messenger handler only ever see these semantic names, never
     * a transition string.
     */
    public function markSchemaJobRunning(string $id): void;

    public function markSchemaJobApplied(string $id): void;

    public function markSchemaJobFailed(string $id, string $errorMessage): void;

    /**
     * Runs one bounded batch of `UPDATE ... SET new = CAST(old AS type)`,
     * advances the job's cursor, and reports whether more rows remain.
     * The whole batch is one statement - no per-row loop.
     *
     * @return array{processed: int, lastId: ?string, done: bool}
     */
    public function runBackfillBatch(
        string $jobId,
        string $tableName,
        string $oldColumnName,
        string $newColumnName,
        FieldType $newType,
        ?string $afterId,
        int $batchSize,
    ): array;
}
