<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\EntityDefinitionGatewayInterface;
use Xplaya\Core\Access\Contract\PhysicalTableCatalogInterface;
use Xplaya\Core\Access\Contract\SchemaGatewayInterface;
use Xplaya\Core\Access\Meta\BoolIcon;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\LinkTemplate;
use Xplaya\Core\Access\Meta\SchemaJobStatus;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\SchemaJob;
use Xplaya\Core\Infrastructure\SchemaJobStateMachine;

/**
 * Plain PDO, same reasoning as PdoPermissionGateway: the schema catalog's
 * own tables are read and written with fixed, simply-keyed queries, so
 * there is no need for Doctrine DBAL here. One class implements both
 * interfaces because both read and write the same tables and run the same
 * DDL - splitting the interfaces was about the Access/Contract boundary,
 * not about needing two implementations.
 */
final class SchemaGateway implements EntityDefinitionGatewayInterface, SchemaGatewayInterface, PhysicalTableCatalogInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
        private readonly SchemaJobStateMachine $stateMachine = new SchemaJobStateMachine(),
    ) {
    }

    // ------------------------------------------------------------------
    // EntityDefinitionGatewayInterface
    // ------------------------------------------------------------------

    public function findReadyEntities(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, name, table_name, supports_own_scope, supports_team_scope, edit_by_default, records_history, edit_by_default_override, records_history_override
             FROM {$this->naming->physical('entity_definition')}
             WHERE is_ready = 1 AND deleted = 0"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'tableName' => $row['table_name'],
                'supportsOwnScope' => (bool) $row['supports_own_scope'],
                'supportsTeamScope' => (bool) $row['supports_team_scope'],
                'editableByDefault' => (bool) $row['edit_by_default'],
                'recordsHistory' => (bool) $row['records_history'],
                'editableByDefaultOverride' => $row['edit_by_default_override'] === null ? null : (bool) $row['edit_by_default_override'],
                'recordsHistoryOverride' => $row['records_history_override'] === null ? null : (bool) $row['records_history_override'],
            ];
        }

        return $rows;
    }

    public function findReadyFields(string $entityDefinitionId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT logical_name, column_name, field_type, format, link_template, validation_pattern, enum_source_entity, nullable, is_personal_data, deprecated, required, required_default, help_text, date_precision, default_expression, read_only, matrix_columns, matrix_actions, bool_icon
             FROM {$this->naming->physical('field_definition')}
             WHERE entity_definition_id = :entityDefinitionId AND is_ready = 1 AND deleted = 0
             ORDER BY created_at ASC, (logical_name = 'name') DESC, (logical_name = 'detail') DESC, id ASC"
        );
        $stmt->execute(['entityDefinitionId' => $entityDefinitionId]);

        // 'name' y 'detail' nacen juntos al crear la entidad, en el mismo
        // segundo: sin este desempate el orden lo decidía el id aleatorio
        // y el detalle mostraba Detalle antes que Nombre.
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'logicalName' => $row['logical_name'],
                'column' => $row['column_name'],
                'type' => $row['field_type'],
                'format' => $row['format'] !== null ? FieldFormat::from($row['format']) : null,
                'linkTemplate' => $row['link_template'] !== null ? LinkTemplate::from($row['link_template']) : null,
                'validationPattern' => $row['validation_pattern'],
                'nullable' => (bool) $row['nullable'],
                'isPersonalData' => (bool) $row['is_personal_data'],
                'deprecated' => (bool) $row['deprecated'],
                'required' => (bool) $row['required'],
                'requiredDefault' => $row['required_default'],
                'enumSourceEntity' => $row['enum_source_entity'],
                'helpText' => $row['help_text'],
                'datePrecision' => $row['date_precision'] !== null ? DatePrecision::from($row['date_precision']) : null,
                'defaultExpression' => $row['default_expression'],
                'readOnly' => (bool) $row['read_only'],
                'matrixColumns' => \Xplaya\Core\Access\Meta\MatrixColumn::fromStored($row['matrix_columns']),
                'matrixActions' => (bool) $row['matrix_actions'],
                'boolIcon' => BoolIcon::tryFrom((string) $row['bool_icon']),
            ];
        }

        return $rows;
    }

    // ------------------------------------------------------------------
    // SchemaGatewayInterface - entity/field definitions
    // ------------------------------------------------------------------

    public function findEntityDefinitionByName(string $name): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, table_name, supports_own_scope, supports_team_scope, is_customizable, edit_by_default, records_history
             FROM {$this->naming->physical('entity_definition')}
             WHERE name = :name AND deleted = 0"
        );
        $stmt->execute(['name' => $name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'id' => $row['id'],
            'tableName' => $row['table_name'],
            'supportsOwnScope' => (bool) $row['supports_own_scope'],
            'supportsTeamScope' => (bool) $row['supports_team_scope'],
            'isCustomizable' => (bool) $row['is_customizable'],
            'editableByDefault' => (bool) $row['edit_by_default'],
            'recordsHistory' => (bool) $row['records_history'],
        ];
    }

    public function findEntityDefinitionById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name, table_name
             FROM {$this->naming->physical('entity_definition')}
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return ['id' => $row['id'], 'name' => $row['name'], 'tableName' => $row['table_name']];
    }

    public function insertEntityDefinition(
        string $id,
        string $name,
        string $tableName,
        bool $supportsOwnScope,
        bool $supportsTeamScope,
        bool $editableByDefault = false,
    ): void {
        $this->assertIdentifier($tableName);

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('entity_definition')}
                (id, name, table_name, supports_own_scope, supports_team_scope, edit_by_default, is_ready, created_at, modified_at, deleted)
             VALUES (:id, :name, :tableName, :supportsOwnScope, :supportsTeamScope, :editableByDefault, 0, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $id,
            'name' => $name,
            'tableName' => $tableName,
            'supportsOwnScope' => $supportsOwnScope ? 1 : 0,
            'supportsTeamScope' => $supportsTeamScope ? 1 : 0,
            'editableByDefault' => $editableByDefault ? 1 : 0,
        ]);
    }

    public function insertEntityTypeCatalogRow(string $name): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('entity_type')} (name, is_custom, created_at)
             VALUES (:name, 1, NOW())
             ON DUPLICATE KEY UPDATE name = name"
        );
        $stmt->execute(['name' => $name]);
    }

    public function markEntityReady(string $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('entity_definition')}
             SET is_ready = 1, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);
    }

    public function setEntityCustomizable(string $entityDefinitionId, bool $isCustomizable): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('entity_definition')}
             SET is_customizable = :isCustomizable, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $entityDefinitionId, 'isCustomizable' => $isCustomizable ? 1 : 0]);
    }

    public function setEntityEditableByDefault(string $entityDefinitionId, bool $editableByDefault): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('entity_definition')}
             SET edit_by_default = :editableByDefault, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $entityDefinitionId, 'editableByDefault' => $editableByDefault ? 1 : 0]);
    }

    public function setEntityRecordsHistory(string $entityDefinitionId, bool $recordsHistory): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('entity_definition')}
             SET records_history = :recordsHistory, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $entityDefinitionId, 'recordsHistory' => $recordsHistory ? 1 : 0]);
    }

    public function setEntityCodeOverrides(string $entityDefinitionId, ?bool $editableByDefault, ?bool $recordsHistory): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('entity_definition')}
             SET edit_by_default_override = :editable, records_history_override = :history, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $entityDefinitionId,
            'editable' => $editableByDefault === null ? null : ($editableByDefault ? 1 : 0),
            'history' => $recordsHistory === null ? null : ($recordsHistory ? 1 : 0),
        ]);
    }

    public function setEntityScope(string $entityDefinitionId, bool $supportsOwnScope, bool $supportsTeamScope): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('entity_definition')}
             SET supports_own_scope = :own, supports_team_scope = :team, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $entityDefinitionId, 'own' => $supportsOwnScope ? 1 : 0, 'team' => $supportsTeamScope ? 1 : 0]);
    }

    public function deleteEntityDefinition(string $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('entity_definition')}
             SET deleted = 1, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);
    }

    public function createEntityTable(string $tableName, bool $supportsOwnScope): void
    {
        $this->assertIdentifier($tableName);
        $physical = $this->naming->physical($tableName);

        // Mirrors every hand-written entity's system columns exactly
        // ("Columnas de auditoría") - only assignedUserId is
        // conditional, on the same flag ScopeResolver uses for 'own'.
        $columns = [
            'id VARCHAR(24) NOT NULL',
            'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
            'modified_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
            'created_by_id VARCHAR(24) NULL',
            'modified_by_id VARCHAR(24) NULL',
        ];
        if ($supportsOwnScope) {
            $columns[] = 'assigned_user_id VARCHAR(24) NULL';
        }
        $columns[] = 'deleted TINYINT(1) NOT NULL DEFAULT 0';

        // Table/column names are concatenated, never bound - see
        // assertIdentifier(). $columns above is fixed, code-authored SQL,
        // not caller input.
        $sql = sprintf(
            'CREATE TABLE `%s` (%s, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            $physical,
            implode(', ', $columns),
        );

        $this->pdo->exec($sql);
    }

    public function createJunctionTable(string $tableName, string $columnA, string $columnB): void
    {
        $this->assertIdentifier($tableName);
        $this->assertIdentifier($columnA);
        $this->assertIdentifier($columnB);
        $physical = $this->naming->physical($tableName);

        // Mismo forma fija que `account_contact` (database/schema.sql §6),
        // sin la columna `role` - eso era especifico de esa relacion
        // historica puntual, nunca parte del mecanismo generico. Nombres de
        // columna concatenados, nunca bindeados - ver assertIdentifier().
        $sql = sprintf(
            'CREATE TABLE `%s` (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `%s` VARCHAR(24) NOT NULL,
                `%s` VARCHAR(24) NOT NULL,
                deleted TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY `uq_%s` (`%s`, `%s`),
                KEY `idx_%s_%s` (`%s`),
                KEY `idx_%s_%s` (`%s`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            $physical,
            $columnA,
            $columnB,
            $physical,
            $columnA,
            $columnB,
            $physical,
            $columnA,
            $columnA,
            $physical,
            $columnB,
            $columnB,
        );

        $this->pdo->exec($sql);
    }

    /**
     * Tablas que existen de verdad en la base (SHOW TABLES). Metadatos del
     * esquema, igual que describeColumns(): lo usa Setup IA para que un plan
     * no reutilice el nombre de una tabla del sistema.
     */
    public function physicalTableNames(): array
    {
        $stmt = $this->pdo->query('SHOW TABLES');
        $names = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_COLUMN, 0);

        return array_values(array_map('strval', $names));
    }

    public function describeColumns(string $tableName): array
    {
        $physical = $this->naming->physical($tableName);

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME, IS_NULLABLE
             FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = :tableName'
        );
        $stmt->execute(['tableName' => $physical]);

        $columns = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $columns[$row['COLUMN_NAME']] = ['nullable' => $row['IS_NULLABLE'] === 'YES'];
        }

        return $columns;
    }

    public function fieldExists(string $entityDefinitionId, string $logicalName): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1
             FROM {$this->naming->physical('field_definition')}
             WHERE entity_definition_id = :entityDefinitionId AND logical_name = :logicalName AND deleted = 0"
        );
        $stmt->execute(['entityDefinitionId' => $entityDefinitionId, 'logicalName' => $logicalName]);

        return $stmt->fetchColumn() !== false;
    }

    public function deletedFieldExists(string $entityDefinitionId, string $logicalName): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1
             FROM {$this->naming->physical('field_definition')}
             WHERE entity_definition_id = :entityDefinitionId AND logical_name = :logicalName AND deleted = 1"
        );
        $stmt->execute(['entityDefinitionId' => $entityDefinitionId, 'logicalName' => $logicalName]);

        return $stmt->fetchColumn() !== false;
    }

    public function findFieldDefinition(string $entityDefinitionId, string $logicalName): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, logical_name, column_name, field_type, nullable, is_personal_data, deprecated, default_value, required, required_default, enum_source_entity, help_text, default_expression, read_only, validation_pattern, matrix_columns, matrix_actions, bool_icon
             FROM {$this->naming->physical('field_definition')}
             WHERE entity_definition_id = :entityDefinitionId AND logical_name = :logicalName AND deleted = 0"
        );
        $stmt->execute(['entityDefinitionId' => $entityDefinitionId, 'logicalName' => $logicalName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'id' => $row['id'],
            'logicalName' => $row['logical_name'],
            'columnName' => $row['column_name'],
            'type' => $row['field_type'],
            'matrixColumns' => \Xplaya\Core\Access\Meta\MatrixColumn::fromStored($row['matrix_columns']),
            'matrixActions' => (bool) $row['matrix_actions'],
            'nullable' => (bool) $row['nullable'],
            'isPersonalData' => (bool) $row['is_personal_data'],
            'deprecated' => (bool) $row['deprecated'],
            'defaultValue' => $row['default_value'],
            'required' => (bool) $row['required'],
            'requiredDefault' => $row['required_default'],
            'enumSourceEntity' => $row['enum_source_entity'],
            'helpText' => $row['help_text'],
            'defaultExpression' => $row['default_expression'],
            'readOnly' => (bool) $row['read_only'],
            'validationPattern' => $row['validation_pattern'],
            'boolIcon' => $row['bool_icon'],
        ];
    }

    public function fieldLogicalNames(string $entityDefinitionId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT logical_name
             FROM {$this->naming->physical('field_definition')}
             WHERE entity_definition_id = :entityDefinitionId AND deleted = 0"
        );
        $stmt->execute(['entityDefinitionId' => $entityDefinitionId]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public function findFieldDefinitionById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, entity_definition_id, logical_name, column_name, field_type, nullable, deprecated, required, required_default
             FROM {$this->naming->physical('field_definition')}
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'id' => $row['id'],
            'entityDefinitionId' => $row['entity_definition_id'],
            'logicalName' => $row['logical_name'],
            'columnName' => $row['column_name'],
            'type' => $row['field_type'],
            'nullable' => (bool) $row['nullable'],
            'deprecated' => (bool) $row['deprecated'],
            'required' => (bool) $row['required'],
            'requiredDefault' => $row['required_default'],
        ];
    }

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
    ): void {
        $this->assertIdentifier($columnName);

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('field_definition')}
                (id, entity_definition_id, logical_name, column_name, field_type, format, link_template, validation_pattern, nullable, default_value, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted, help_text, date_precision, matrix_columns, matrix_actions)
             VALUES (:id, :entityDefinitionId, :logicalName, :columnName, :fieldType, :format, :linkTemplate, :validationPattern, :nullable, :defaultValue, :isPersonalData, 0, 0, NOW(), NOW(), 0, :helpText, :datePrecision, :matrixColumns, :matrixActions)"
        );
        $stmt->execute([
            'id' => $id,
            'entityDefinitionId' => $entityDefinitionId,
            'logicalName' => $logicalName,
            'columnName' => $columnName,
            'fieldType' => $type->value,
            'format' => $format?->value,
            'linkTemplate' => $linkTemplate?->value,
            'validationPattern' => $validationPattern,
            'nullable' => $nullable ? 1 : 0,
            'defaultValue' => $defaultValue,
            'isPersonalData' => $isPersonalData ? 1 : 0,
            'helpText' => $helpText,
            'datePrecision' => $datePrecision?->value,
            'matrixActions' => $matrixActions ? 1 : 0,
            'matrixColumns' => $matrixColumns === [] ? null : json_encode(\Xplaya\Core\Access\Meta\MatrixColumn::toStored($matrixColumns), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    public function addUniqueKey(string $tableName, string $columnName, bool $withDeleted = false): void
    {
        $this->assertIdentifier($tableName);
        $this->assertIdentifier($columnName);

        $physical = $this->naming->physical($tableName);

        // Nombre de indice concatenado a partir de identificadores ya
        // validados (assertIdentifier() de arriba) - mismo criterio que
        // createJunctionTable() para uq_%s. $columnName solo, nunca
        // $tableName incluido en el nombre del indice fisico: dos
        // relaciones OneToOne sobre la misma tabla nunca comparten columna
        // FK (cada una provisiona la suya propia via provisionField()), asi
        // que no hace falta desambiguar mas.
        $sql = sprintf(
            'ALTER TABLE `%s` ADD UNIQUE KEY `uq_%s` (`%s`%s)',
            $physical,
            $columnName,
            $columnName,
            $withDeleted ? ', `deleted`' : '',
        );

        $this->pdo->exec($sql);
    }

    public function addColumn(
        string $tableName,
        string $columnName,
        FieldType $type,
        bool $nullable,
        ?string $defaultValue,
    ): void {
        $this->assertIdentifier($tableName);
        $this->assertIdentifier($columnName);

        $physical = $this->naming->physical($tableName);
        $sqlType = $this->sqlTypeFor($type);
        $nullSql = $nullable ? 'NULL' : 'NOT NULL';

        // Quoted uniformly, numeric defaults included: MariaDB/MySQL
        // coerce a quoted numeric literal to the column type, and this
        // is the only way a VARCHAR/TEXT default with arbitrary content
        // can be embedded in DDL without becoming a second parser for
        // SQL syntax.
        $defaultSql = $defaultValue !== null ? ' DEFAULT ' . $this->pdo->quote($defaultValue) : '';

        $sql = sprintf(
            'ALTER TABLE `%s` ADD COLUMN `%s` %s %s%s, ALGORITHM=INSTANT',
            $physical,
            $columnName,
            $sqlType,
            $nullSql,
            $defaultSql,
        );

        $this->pdo->exec($sql);
    }

    public function markFieldReady(string $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET is_ready = 1, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);
    }

    public function markFieldDeprecated(string $fieldDefinitionId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET deprecated = 1, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $fieldDefinitionId]);
    }

    public function deleteFieldDefinition(string $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET deleted = 1, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);
    }

    public function updateFieldDefinition(
        string $id,
        ?string $defaultValue,
        bool $isPersonalData,
        bool $nullable,
        ?string $helpText = null,
    ): void {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET default_value = :defaultValue, is_personal_data = :isPersonalData, nullable = :nullable, help_text = :helpText, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'defaultValue' => $defaultValue,
            'isPersonalData' => $isPersonalData ? 1 : 0,
            'nullable' => $nullable ? 1 : 0,
            'helpText' => $helpText,
        ]);
    }

    public function updateMatrixColumns(string $id, array $columns): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET matrix_columns = :columns, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'columns' => json_encode(\Xplaya\Core\Access\Meta\MatrixColumn::toStored($columns), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    public function updateFieldRequired(string $id, bool $required, ?string $requiredDefault): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET required = :required, required_default = :requiredDefault, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'required' => $required ? 1 : 0,
            'requiredDefault' => $requiredDefault,
        ]);
    }

    public function updateFieldReadOnly(string $id, bool $readOnly): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET read_only = :readOnly, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id, 'readOnly' => $readOnly ? 1 : 0]);
    }

    public function updateFieldBoolIcon(string $id, ?BoolIcon $icon): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET bool_icon = :icon, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id, 'icon' => $icon?->value]);
    }

    public function updateFieldDefaultExpression(string $id, ?string $expression): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET default_expression = :expression, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id, 'expression' => $expression]);
    }

    public function updateFieldValidationPattern(string $id, ?string $pattern): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET validation_pattern = :pattern, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id, 'pattern' => $pattern]);
    }

    public function updateFieldEnumSourceEntity(string $id, ?string $sourceEntity): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_definition')}
             SET enum_source_entity = :sourceEntity, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'sourceEntity' => $sourceEntity,
        ]);
    }

    public function modifyColumn(
        string $tableName,
        string $columnName,
        FieldType $type,
        bool $nullable,
        ?string $defaultValue,
    ): void {
        $this->assertIdentifier($tableName);
        $this->assertIdentifier($columnName);

        $physical = $this->naming->physical($tableName);
        $sqlType = $this->sqlTypeFor($type);
        $nullSql = $nullable ? 'NULL' : 'NOT NULL';
        $defaultSql = $defaultValue !== null ? ' DEFAULT ' . $this->pdo->quote($defaultValue) : '';

        $sql = sprintf(
            'ALTER TABLE `%s` MODIFY COLUMN `%s` %s %s%s',
            $physical,
            $columnName,
            $sqlType,
            $nullSql,
            $defaultSql,
        );

        $this->pdo->exec($sql);
    }

    public function countRows(string $tableName): int
    {
        $this->assertIdentifier($tableName);
        $physical = $this->naming->physical($tableName);

        return (int) $this->pdo->query("SELECT COUNT(*) FROM `{$physical}`")->fetchColumn();
    }

    public function backfillNullColumn(string $tableName, string $columnName, string $value): int
    {
        $this->assertIdentifier($tableName);
        $this->assertIdentifier($columnName);

        $physical = $this->naming->physical($tableName);

        $stmt = $this->pdo->prepare(
            "UPDATE `{$physical}` SET `{$columnName}` = :value WHERE `{$columnName}` IS NULL"
        );
        $stmt->execute(['value' => $value]);

        return $stmt->rowCount();
    }

    // ------------------------------------------------------------------
    // SchemaGatewayInterface - cambio de tipo de un campo
    // ------------------------------------------------------------------

    public function insertSchemaJob(
        string $id,
        string $entityDefinitionId,
        string $oldFieldDefinitionId,
        string $newFieldDefinitionId,
        ?int $rowsTotal,
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('schema_job')}
                (id, entity_definition_id, old_field_definition_id, new_field_definition_id, status, rows_total, rows_processed, created_at, modified_at, deleted)
             VALUES (:id, :entityDefinitionId, :oldFieldDefinitionId, :newFieldDefinitionId, :status, :rowsTotal, 0, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $id,
            'entityDefinitionId' => $entityDefinitionId,
            'oldFieldDefinitionId' => $oldFieldDefinitionId,
            'newFieldDefinitionId' => $newFieldDefinitionId,
            'status' => SchemaJobStatus::Pending->value,
            'rowsTotal' => $rowsTotal,
        ]);
    }

    public function findSchemaJob(string $id): ?SchemaJob
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, entity_definition_id, old_field_definition_id, new_field_definition_id,
                    status, last_processed_id, rows_total, rows_processed, error_message
             FROM {$this->naming->physical('schema_job')}
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return new SchemaJob(
            id: $row['id'],
            entityDefinitionId: $row['entity_definition_id'],
            oldFieldDefinitionId: $row['old_field_definition_id'],
            newFieldDefinitionId: $row['new_field_definition_id'],
            status: SchemaJobStatus::from($row['status']),
            lastProcessedId: $row['last_processed_id'],
            rowsTotal: $row['rows_total'] !== null ? (int) $row['rows_total'] : null,
            rowsProcessed: (int) $row['rows_processed'],
            errorMessage: $row['error_message'],
        );
    }

    public function markSchemaJobRunning(string $id): void
    {
        $this->transitionSchemaJob($id, fn (SchemaJob $job) => $this->stateMachine->start($job));
    }

    public function markSchemaJobApplied(string $id): void
    {
        $this->transitionSchemaJob($id, fn (SchemaJob $job) => $this->stateMachine->complete($job));
    }

    public function markSchemaJobFailed(string $id, string $errorMessage): void
    {
        $this->transitionSchemaJob($id, fn (SchemaJob $job) => $this->stateMachine->fail($job), $errorMessage);
    }

    /** @param callable(SchemaJob): void $transition */
    private function transitionSchemaJob(string $id, callable $transition, ?string $errorMessage = null): void
    {
        $job = $this->findSchemaJob($id);
        if ($job === null) {
            throw new \LogicException(sprintf('Schema job "%s" does not exist.', $id));
        }

        // Throws via SchemaJobStateMachine if the transition is not valid
        // from the job's current status - nothing below is reached, and
        // the row is left exactly as it was.
        $transition($job);

        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('schema_job')}
             SET status = :status, error_message = :errorMessage, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'status' => $job->getStatus(),
            'errorMessage' => $errorMessage,
            'id' => $id,
        ]);
    }

    public function runBackfillBatch(
        string $jobId,
        string $tableName,
        string $oldColumnName,
        string $newColumnName,
        FieldType $newType,
        ?string $afterId,
        int $batchSize,
    ): array {
        $this->assertIdentifier($tableName);
        $this->assertIdentifier($oldColumnName);
        $this->assertIdentifier($newColumnName);
        $physical = $this->naming->physical($tableName);

        // Fetch the exact set of ids this batch will touch first, so the
        // UPDATE targets a known, fixed list (WHERE id IN (...)) instead
        // of re-deriving "the next N rows" a second time - which a
        // concurrent insert into this business table (unrelated to the
        // schema lock, which only guards other schema operations) could
        // otherwise make ambiguous.
        if ($afterId !== null) {
            $selectStmt = $this->pdo->prepare(
                "SELECT id FROM `{$physical}` WHERE id > :afterId ORDER BY id ASC LIMIT :batchSize"
            );
            $selectStmt->bindValue('afterId', $afterId, PDO::PARAM_STR);
        } else {
            $selectStmt = $this->pdo->prepare(
                "SELECT id FROM `{$physical}` ORDER BY id ASC LIMIT :batchSize"
            );
        }
        $selectStmt->bindValue('batchSize', $batchSize, PDO::PARAM_INT);
        $selectStmt->execute();
        $ids = $selectStmt->fetchAll(PDO::FETCH_COLUMN);

        if ($ids === []) {
            return ['processed' => 0, 'lastId' => $afterId, 'done' => true];
        }

        $castType = $this->castTypeFor($newType);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $updateStmt = $this->pdo->prepare(
            "UPDATE `{$physical}` SET `{$newColumnName}` = CAST(`{$oldColumnName}` AS {$castType}) WHERE id IN ({$placeholders})"
        );
        $updateStmt->execute($ids);

        // $ids came back ORDER BY id ASC, so the last element is the
        // batch's cursor regardless of what the id values actually mean.
        $lastId = $ids[count($ids) - 1];
        $done = count($ids) < $batchSize;

        $progressStmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('schema_job')}
             SET last_processed_id = :lastId, rows_processed = rows_processed + :count, modified_at = NOW()
             WHERE id = :jobId"
        );
        $progressStmt->execute(['lastId' => $lastId, 'count' => count($ids), 'jobId' => $jobId]);

        return ['processed' => count($ids), 'lastId' => $lastId, 'done' => $done];
    }

    /**
     * FieldType::Enum has no mapping here on purpose - it would need a
     * value set this schema does not model yet, and SchemaSynchronizer
     * rejects it before addColumn() is ever called.
     *
     * FieldType::Id DOES map here, to VARCHAR(24) - the exact shape every
     * id column in this schema already has (createEntityTable() above:
     * `id`, `created_by_id`, `modified_by_id`, `assigned_user_id`, all
     * VARCHAR(24), matching IdGeneratorInterface's own id format). Before
     * relations existed, addColumn() was simply never called with FieldType::Id -
     * addField()'s public gate excludes it (still does, on purpose: an
     * administrator adding an ordinary field never needs it) and nothing
     * else called addColumn() at all. createRelation() is the
     * first caller that legitimately does: a relation's FK column is
     * exactly this shape - a reference to another row's `id` - and
     * SchemaSynchronizer::provisionField() reaches this directly with
     * FieldType::Id for that one case.
     */
    private function sqlTypeFor(FieldType $type): string
    {
        return match ($type) {
            FieldType::Id => 'VARCHAR(24)',
            FieldType::String => 'VARCHAR(255)',
            FieldType::Text => 'TEXT',
            FieldType::Int => 'INT',
            FieldType::Decimal => 'DECIMAL(14,2)',
            FieldType::Bool => 'TINYINT(1)',
            FieldType::DateTime => 'DATETIME',
            // B045: DATE/TIME reales, distintas de DATETIME - ver el
            // docblock de FieldType sobre por qué esto no reusa el mismo
            // patrón de FieldFormat (una pista sobre un storage
            // compartido). Access\Meta\DatePrecision (Fecha completa vs.
            // solo mes/año) NO cambia esto - las dos precisiones de un
            // FieldType::Date comparten esta misma columna DATE.
            FieldType::Date => 'DATE',
            FieldType::Time => 'TIME',
            // Deliberadamente NO un ENUM(...) nativo de MySQL/MariaDB
            // (B007): la lista de valores permitidos vive en
            // xplaya_field_enum_value, administrable sin tocar el DDL de
            // esta columna - agregar/borrar/renombrar un valor del
            // catálogo nunca dispara un ALTER TABLE. Mismo VARCHAR que
            // FieldFormat usa para Teléfono/Correo/Web: la validez del
            // valor la impone RowMapper::assertEnumValue() antes de
            // escribir (regla 8, sin CHECK ni FK), no la base. 100
            // caracteres alcanza de sobra para un código de valor
            // (snake_case, autocompletado desde la etiqueta).
            FieldType::Enum => 'VARCHAR(100)',
            // Una matriz: lista de filas guardada como JSON (MariaDB lo
            // valida con JSON_VALID). Como TEXT, no admite DEFAULT.
            FieldType::Matrix => 'JSON',
            // The id of the file row (a VARCHAR(24) like every other id).
            FieldType::File => 'VARCHAR(24)',
            // Comma-separated file ids (see FileList).
            FieldType::Files => 'TEXT',
        };
    }

    /**
     * The MySQL/MariaDB CAST() target syntax for a field type - distinct
     * from sqlTypeFor() above, which is column DDL syntax (e.g. CAST has
     * no VARCHAR, TINYINT, or TEXT target; it has CHAR and SIGNED). Only
     * ever called with a $type from SchemaSynchronizer's own supported
     * transition matrix, never directly from user input.
     */
    private function castTypeFor(FieldType $type): string
    {
        return match ($type) {
            FieldType::Int, FieldType::Bool => 'SIGNED',
            FieldType::Decimal => 'DECIMAL(14,2)',
            FieldType::String => 'CHAR(255)',
            FieldType::Text => 'CHAR',
            FieldType::DateTime => 'DATETIME',
            // B045: Date/Time nunca son un TARGET valido de cambio de tipo
            // hoy (SchemaSynchronizer::SUPPORTED_TYPE_TRANSITIONS solo los
            // ofrece como ORIGEN, hacia String) - se agrupan con Id/Enum
            // en vez de sumarles un valor de CAST propio que jamas se va a
            // usar, mismo criterio que ya aplicaba a esos dos.
            FieldType::Id, FieldType::Enum, FieldType::Date, FieldType::Time, FieldType::Matrix, FieldType::File, FieldType::Files => throw new \LogicException(sprintf(
                'SchemaGateway cannot CAST into FieldType::%s.',
                $type->name,
            )),
        };
    }

    /**
     * Table and column names are concatenated into DDL, never bound as a
     * parameter - an identifier can never be a placeholder. Same shape and
     * same reasoning as TableNaming's own constructor guard.
     */
    private function assertIdentifier(string $identifier): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $identifier) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'El identificador "%s" no es válido: debe empezar con una letra minúscula y usar solo letras minúsculas sin tildes, números y guion bajo.',
                $identifier,
            ));
        }
    }
}
