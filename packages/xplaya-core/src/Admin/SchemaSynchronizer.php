<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\SchemaGatewayInterface;
use Xplaya\Core\Access\Meta\FieldType;

/**
 * The one authorized path from "an administrator wants this" to "the table
 * matches" - docs/10 §1, scoped for now to the two operations docs/10 §7
 * approved: create an entity, and add a field when the operation is
 * instant. No cost classification with branches for a queue, no
 * expand-and-contract, no rollback - none of that exists yet, so both
 * methods either do the whole thing synchronously or reject the request.
 *
 * Lives in the Admin layer reserved in deptrac.yaml since before this
 * class existed - the one layer of the core allowed to depend on both
 * Access and Schema, because it is the part that will not travel in a
 * trimmed-down xplaya/access package (docs/11 §4).
 */
final class SchemaSynchronizer
{
    /** FieldType::Id is always the synthesized primary key; FieldType::Enum has no value-set storage in this schema yet (docs/10 §7). */
    private const UNSUPPORTED_FIELD_TYPES = [FieldType::Id, FieldType::Enum];

    public function __construct(
        private readonly SchemaGatewayInterface $schema,
        private readonly IdGeneratorInterface $ids,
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
        if ($this->schema->findEntityDefinitionByName($name) !== null) {
            throw new \LogicException(sprintf('An entity named "%s" already exists.', $name));
        }

        $id = $this->ids->generate();

        $this->schema->insertEntityDefinition($id, $name, $tableName, $supportsOwnScope, $supportsTeamScope);
        $this->schema->insertEntityTypeCatalogRow($name);
        $this->schema->createEntityTable($tableName, $supportsOwnScope);

        $this->verifySystemColumns($tableName, $supportsOwnScope);

        $this->schema->markEntityReady($id);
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

        if (!$nullable && $defaultValue === null) {
            throw new \InvalidArgumentException(
                'A NOT NULL field needs an explicit default - MariaDB fills silence with implicit '
                . 'values (empty string, zero) instead of stopping you (docs/10 §2 "Una corrección a la premisa").',
            );
        }

        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        if ($this->schema->fieldExists($entity['id'], $logicalName)) {
            throw new \LogicException(sprintf('Field "%s" already exists on "%s".', $logicalName, $entityName));
        }

        $fieldId = $this->ids->generate();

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
        $this->schema->addColumn($entity['tableName'], $columnName, $type, $nullable, $defaultValue);

        $this->verifyColumn($entity['tableName'], $columnName, $nullable);

        $this->schema->markFieldReady($fieldId);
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
