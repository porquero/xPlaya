<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Meta\FieldType;

/**
 * What Admin\SchemaSynchronizer needs to create an entity and add an
 * instant field (docs/10 §7): write the two definition tables, run the
 * DDL, and verify against information_schema. Lives in Access/Contract for
 * the same Security/Infrastructure isolation reason as
 * PermissionGatewayInterface and EntityDefinitionGatewayInterface.
 *
 * Every method here takes structured values, never a fragment of SQL - the
 * implementation decides column types and quoting, so SchemaSynchronizer
 * stays as free of SQL as ScopeResolver or FieldSecurity are.
 */
interface SchemaGatewayInterface
{
    /** @return array{id: string, tableName: string, supportsOwnScope: bool, supportsTeamScope: bool}|null */
    public function findEntityDefinitionByName(string $name): ?array;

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
     * CREATE TABLE with system columns only - id, timestamps, audit ids,
     * deleted, and assignedUserId when $supportsOwnScope (docs/10 §4
     * "Crear entidad", §7 "Columnas de auditoría").
     */
    public function createEntityTable(string $tableName, bool $supportsOwnScope): void;

    /** @return array<string, array{nullable: bool}> Keyed by physical column name - what information_schema actually has, for verification. */
    public function describeColumns(string $tableName): array;

    public function fieldExists(string $entityDefinitionId, string $logicalName): bool;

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
}
