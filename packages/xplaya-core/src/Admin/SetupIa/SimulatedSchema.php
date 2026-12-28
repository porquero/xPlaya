<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * El esquema "tal como quedaría" mientras SetupPlanValidator recorre un
 * plan: arranca como copia de la foto (SchemaSnapshot) y cada operación sin
 * errores le aplica su efecto, de modo que la operación siguiente se valide
 * contra lo que las anteriores ya habrían creado. Nunca toca la base ni la
 * foto original.
 */
final class SimulatedSchema
{
    /** @var array<string, array<string, mixed>> */
    private array $entities = [];

    /** @var array<string, bool> tablas lógicas (de entidades y tablas puente) */
    private array $tables = [];

    /** @var array<string, string> entidad => id de la operación createEntity que la crea */
    private array $plannedEntities = [];

    private bool $baseCurrencyConfigured = false;

    public static function fromSnapshot(SchemaSnapshot $snapshot): self
    {
        $sim = new self();
        $sim->baseCurrencyConfigured = $snapshot->baseCurrencyConfigured;

        foreach ($snapshot->reservedTables as $table) {
            $sim->tables[$table] = true;
        }

        foreach ($snapshot->entities() as $name => $entity) {
            $fields = [];
            foreach ($entity['fields'] ?? [] as $field) {
                $fields[(string) $field['name']] = $field;
            }
            $relations = [];
            foreach ($entity['relations'] ?? [] as $relation) {
                $relations[(string) $relation['name']] = $relation;
                if (($relation['viaTable'] ?? null) !== null) {
                    $sim->tables[(string) $relation['viaTable']] = true;
                }
            }

            $entity['fields'] = $fields;
            $entity['relations'] = $relations;
            $sim->entities[$name] = $entity;

            if (($entity['table'] ?? '') !== '') {
                $sim->tables[(string) $entity['table']] = true;
            }
        }

        return $sim;
    }

    public function planEntity(string $entityName, string $operationId): void
    {
        $this->plannedEntities[$entityName] ??= $operationId;
    }

    /** Id de la operación que crea $entityName más adelante en el plan, si la hay. */
    public function plannedBy(string $entityName): ?string
    {
        return $this->plannedEntities[$entityName] ?? null;
    }

    public function baseCurrencyConfigured(): bool
    {
        return $this->baseCurrencyConfigured;
    }

    public function has(string $entityName): bool
    {
        return isset($this->entities[$entityName]);
    }

    public function isCodeDefined(string $entityName): bool
    {
        return (bool) ($this->entities[$entityName]['codeDefined'] ?? false);
    }

    public function isCustomizable(string $entityName): bool
    {
        return (bool) ($this->entities[$entityName]['customizable'] ?? false);
    }

    public function table(string $entityName): string
    {
        return (string) ($this->entities[$entityName]['table'] ?? '');
    }

    public function ownScope(string $entityName): bool
    {
        return (bool) ($this->entities[$entityName]['ownScope'] ?? false);
    }

    public function teamScope(string $entityName): bool
    {
        return (bool) ($this->entities[$entityName]['teamScope'] ?? false);
    }

    public function formula(string $entityName): ?string
    {
        $formula = $this->entities[$entityName]['formula'] ?? null;

        return is_string($formula) && trim($formula) !== '' ? $formula : null;
    }

    /** @return array<string, mixed>|null */
    public function field(string $entityName, string $fieldName): ?array
    {
        return $this->entities[$entityName]['fields'][$fieldName] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function fields(string $entityName): array
    {
        return $this->entities[$entityName]['fields'] ?? [];
    }

    /** @return array<string, mixed>|null */
    public function relation(string $entityName, string $relationName): ?array
    {
        return $this->entities[$entityName]['relations'][$relationName] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function relations(string $entityName): array
    {
        return $this->entities[$entityName]['relations'] ?? [];
    }

    /** Un nombre ya está tomado si lo usa un campo o una relación de la entidad. */
    public function hasMember(string $entityName, string $name): bool
    {
        return $this->field($entityName, $name) !== null || $this->relation($entityName, $name) !== null;
    }

    public function hasColumn(string $entityName, string $column): bool
    {
        foreach ($this->fields($entityName) as $field) {
            if (($field['column'] ?? null) === $column) {
                return true;
            }
        }

        return false;
    }

    public function hasTable(string $table): bool
    {
        return isset($this->tables[$table]);
    }

    public function addEntity(string $name, string $table, bool $ownScope, bool $teamScope): void
    {
        $this->entities[$name] = [
            'name' => $name,
            'table' => $table,
            'codeDefined' => false,
            'customizable' => true,
            'ownScope' => $ownScope,
            'teamScope' => $teamScope,
            'formula' => null,
            'fields' => [],
            'relations' => [],
        ];
        $this->tables[$table] = true;

        // createEntity() siempre provisiona estos dos campos de negocio.
        $this->addField($name, $this->newField('name', 'name', 'string', null, true));
        $this->addField($name, $this->newField('detail', 'detail', 'text', null, true));

        // Con alcance propio, la entidad trae además el usuario asignado, igual
        // que aparece en la foto de una entidad que ya existe.
        if ($ownScope) {
            $this->addField($name, $this->newField('assignedUserId', 'assigned_user_id', 'id', null, true));
        }
    }

    public function openCustomization(string $entityName): void
    {
        $this->entities[$entityName]['customizable'] = true;
    }

    /** @param array<string, mixed> $field */
    public function addField(string $entityName, array $field): void
    {
        $this->entities[$entityName]['fields'][(string) $field['name']] = $field;
    }

    /** @param array<string, mixed> $relation */
    public function addRelation(string $entityName, array $relation): void
    {
        $this->entities[$entityName]['relations'][(string) $relation['name']] = $relation;
        if (($relation['viaTable'] ?? null) !== null) {
            $this->tables[(string) $relation['viaTable']] = true;
        }
    }

    public function setRequired(string $entityName, string $fieldName, bool $required): void
    {
        $this->entities[$entityName]['fields'][$fieldName]['required'] = $required;
    }

    public function setReadOnly(string $entityName, string $fieldName, bool $readOnly): void
    {
        $this->entities[$entityName]['fields'][$fieldName]['readOnly'] = $readOnly;
    }

    public function addEnumValue(string $entityName, string $fieldName, string $value, string $label): void
    {
        $this->entities[$entityName]['fields'][$fieldName]['enumValues'][] = ['value' => $value, 'label' => $label];
    }

    public function setEnumSource(string $entityName, string $fieldName, string $sourceEntity): void
    {
        $this->entities[$entityName]['fields'][$fieldName]['enumSource'] = $sourceEntity;
    }

    /**
     * Marks a field as an action-buttons field and records its columns, so a
     * rule that writes one cell of one action can be checked.
     *
     * @param list<\Xplaya\Core\Access\Meta\MatrixColumn> $columns
     */
    public function setMatrixActions(string $entityName, string $fieldName, array $columns): void
    {
        $this->entities[$entityName]['fields'][$fieldName]['matrixActions'] = true;
        $this->entities[$entityName]['fields'][$fieldName]['matrixColumns'] = \Xplaya\Core\Access\Meta\MatrixColumn::toStored($columns);
    }

    public function setFormula(string $entityName, string $script): void
    {
        $this->entities[$entityName]['formula'] = $script;
    }

    /**
     * @return array<string, mixed>
     */
    public function newField(string $name, string $column, string $type, ?string $format, bool $nullable, bool $readOnly = false): array
    {
        return [
            'name' => $name,
            'column' => $column,
            'type' => $type,
            'format' => $format,
            'nullable' => $nullable,
            'required' => false,
            'readOnly' => $readOnly,
            'enumValues' => [],
            'enumSource' => null,
        ];
    }
}
