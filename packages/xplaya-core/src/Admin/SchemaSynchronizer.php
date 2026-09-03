<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\SchemaGatewayInterface;
use Xplaya\Core\Access\Contract\SchemaJobDispatcherInterface;
use Xplaya\Core\Access\Contract\SchemaLockInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\SchemaJobStatus;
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
