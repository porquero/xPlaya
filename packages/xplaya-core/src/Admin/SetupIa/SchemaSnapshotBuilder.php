<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\LabelResolverInterface;
use Xplaya\Core\Access\Contract\PhysicalTableCatalogInterface;
use Xplaya\Core\Access\Contract\SchemaGatewayInterface;
use Xplaya\Core\Access\Contract\SystemSettingGatewayInterface;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Schema\EntityRegistry;

/**
 * Arma la foto del esquema desde el mismo catálogo que xPlaya usa para
 * funcionar (EntityMetaProviderInterface). Ese catálogo solo conoce
 * entidades de xPlaya - las de código y las creadas desde el Entity
 * Manager -, así que ninguna tabla ajena puede aparecer. Como el catálogo se
 * invalida con cada cambio de esquema, la foto se genera en cada solicitud
 * sin mantener un archivo aparte.
 *
 * Solo salen campos de negocio (visibilidad Standard): los de auditoría
 * (System), los obsoletos (Deprecated) y los internos como contraseñas
 * (Internal) quedan fuera.
 */
final class SchemaSnapshotBuilder implements SchemaSnapshotSource
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly EntityRegistry $codeEntities,
        private readonly SchemaGatewayInterface $schema,
        private readonly LabelResolverInterface $labels,
        private readonly SystemSettingGatewayInterface $settings,
        private readonly string $defaultLocale,
        private readonly TableNaming $naming = new TableNaming(),
        private readonly ?PhysicalTableCatalogInterface $physicalTables = null,
        private readonly ?\Xplaya\Core\Access\Contract\ConnectorGatewayInterface $connectorGateway = null,
    ) {
    }

    public function build(): SchemaSnapshot
    {
        $entities = [];

        foreach ($this->entities->all() as $name => $meta) {
            $definitionRow = $this->schema->findEntityDefinitionByName($name);

            $fields = [];
            foreach ($meta->fields as $field) {
                if ($field->visibility !== FieldVisibility::Standard) {
                    continue;
                }
                $fields[] = $this->fieldToArray($name, $field);
            }

            $relations = [];
            foreach ($meta->relations as $relation) {
                $relations[] = [
                    'name' => $relation->name,
                    'type' => $relation->type->value,
                    'target' => $relation->targetEntity,
                    'viaTable' => $relation->viaTable,
                    'managed' => $relation->isManaged,
                ];
            }

            $entities[] = [
                'name' => $name,
                'label' => $this->labels->resolve($name, $this->defaultLocale, $this->defaultLocale, $name),
                'table' => $this->logicalTable($meta->table),
                'codeDefined' => $this->codeEntities->has($name),
                'customizable' => $definitionRow !== null && $definitionRow['isCustomizable'],
                'ownScope' => $meta->supportsOwnScope,
                'teamScope' => $meta->supportsTeamScope,
                'formula' => $meta->formula,
                'fields' => $fields,
                'relations' => $relations,
            ];
        }

        return SchemaSnapshot::fromEntities($entities, $this->settings->findBaseCurrencyId() !== null, $this->reservedTables(), $this->connectors());
    }

    /**
     * The systems a rule may call and what each lets it ask for: names and
     * parameters only. An address, a header or a credential never leaves here,
     * and a scheduled read is not offered because a rule cannot name it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function connectors(): array
    {
        $out = [];
        foreach ($this->connectorGateway?->findAllConnectors() ?? [] as $connector) {
            $operations = [];
            foreach ($this->connectorGateway->findOperationsFor($connector->id) as $operation) {
                if ($operation->isPull()) {
                    continue;
                }
                $operations[] = [
                    'code' => $operation->code,
                    'label' => $operation->label,
                    'params' => array_map(static fn ($p): array => ['name' => $p->name, 'type' => $p->type, 'required' => $p->required], $operation->params),
                ];
            }
            $out[] = ['name' => $connector->name, 'label' => $connector->label, 'active' => $connector->isActive, 'operations' => $operations];
        }

        return $out;
    }

    /**
     * Tablas que ya existen en la base y llevan el prefijo de xPlaya: un
     * plan que cree una entidad o tabla puente con ese nombre físico
     * chocaría al ejecutarse. Se devuelven sin prefijo, como el resto de la
     * foto.
     *
     * @return array<int, string>
     */
    private function reservedTables(): array
    {
        if ($this->physicalTables === null) {
            return [];
        }

        $reserved = [];
        foreach ($this->physicalTables->physicalTableNames() as $physical) {
            if ($this->naming->prefix !== '' && !str_starts_with($physical, $this->naming->prefix)) {
                continue;
            }
            $reserved[] = $this->logicalTable($physical);
        }

        return $reserved;
    }

    /** @return array<string, mixed> */
    private function fieldToArray(string $entityName, FieldDefinition $field): array
    {
        return [
            'name' => $field->logicalName,
            'column' => $field->column,
            'label' => $this->labels->resolve(
                $entityName . '.' . $field->logicalName,
                $this->defaultLocale,
                $this->defaultLocale,
                $field->logicalName,
            ),
            'type' => $field->type->value,
            'format' => $field->format?->value,
            'nullable' => $field->nullable,
            'required' => $field->required,
            'readOnly' => $field->readOnly,
            'enumValues' => array_map(
                static fn ($option): array => ['value' => $option->value, 'label' => $option->label],
                $field->enumOptions,
            ),
            'enumSource' => $field->enumSourceEntity,
            'actionsTarget' => $field->actionsTarget,
            'matrixActions' => $field->matrixActions,
            'matrixColumns' => \Xplaya\Core\Access\Meta\MatrixColumn::toStored($field->matrixColumns),
        ];
    }

    private function logicalTable(string $physical): string
    {
        try {
            return $this->naming->logical($physical);
        } catch (\InvalidArgumentException) {
            return $physical;
        }
    }
}
