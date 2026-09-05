<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\SchemaJob;

/**
 * What Admin\SchemaSynchronizer needs to create an entity, add an instant
 * field (docs/10 §7), and change a field's type via expand-and-contract
 * (docs/10 §8): write the definition tables, run the DDL, verify against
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
    /** @return array{id: string, tableName: string, supportsOwnScope: bool, supportsTeamScope: bool, isCustomizable: bool}|null */
    public function findEntityDefinitionByName(string $name): ?array;

    /** @return array{id: string, name: string, tableName: string}|null */
    public function findEntityDefinitionById(string $id): ?array;

    public function insertEntityDefinition(
        string $id,
        string $name,
        string $tableName,
        bool $supportsOwnScope,
        bool $supportsTeamScope,
    ): void;

    /**
     * Adds the row to `entity_type` that role_permission /
     * role_permission_field reference - the exact use this catalog table
     * was seeded for (database/schema.sql §1).
     */
    public function insertEntityTypeCatalogRow(string $name): void;

    public function markEntityReady(string $id): void;

    /**
     * Toggles is_customizable (docs/18) - the only writer. false blocks
     * addField() from now on without touching fields already added; it
     * never runs DDL and never deletes a field_definition row.
     */
    public function setEntityCustomizable(string $entityDefinitionId, bool $isCustomizable): void;

    /**
     * CREATE TABLE with system columns only - id, timestamps, audit ids,
     * deleted, and assignedUserId when $supportsOwnScope (docs/10 §4
     * "Crear entidad", §7 "Columnas de auditoría").
     */
    public function createEntityTable(string $tableName, bool $supportsOwnScope): void;

    /** @return array<string, array{nullable: bool}> Keyed by physical column name - what information_schema actually has, for verification. */
    public function describeColumns(string $tableName): array;

    public function fieldExists(string $entityDefinitionId, string $logicalName): bool;

    /** @return array{id: string, logicalName: string, columnName: string, type: string, nullable: bool, deprecated: bool}|null */
    public function findFieldDefinition(string $entityDefinitionId, string $logicalName): ?array;

    /** @return array{id: string, entityDefinitionId: string, logicalName: string, columnName: string, type: string, nullable: bool, deprecated: bool}|null */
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
    ): void;

    /** ALTER TABLE ... ADD COLUMN, always the instant shape (docs/10 §2/§7) - nullable, or NOT NULL with an explicit default. */
    public function addColumn(
        string $tableName,
        string $columnName,
        FieldType $type,
        bool $nullable,
        ?string $defaultValue,
    ): void;

    public function markFieldReady(string $id): void;

    /** The old field's column and data stay - it just stops being served (docs/04 §3, docs/10 §8). */
    public function markFieldDeprecated(string $fieldDefinitionId): void;

    public function countRows(string $tableName): int;

    // ------------------------------------------------------------------
    // docs/10 §8: cambio de tipo de un campo (expand-and-contract)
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
     * The whole batch is one statement (docs/10 §8) - no per-row loop.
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
