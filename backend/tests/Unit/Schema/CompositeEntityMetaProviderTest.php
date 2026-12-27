<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Schema;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Xplaya\Core\Access\Contract\EntityDefinitionGatewayInterface;
use Xplaya\Core\Access\Contract\EntityFormulaGatewayInterface;
use Xplaya\Core\Access\Contract\FieldEnumValueGatewayInterface;
use Xplaya\Core\Access\Contract\LayoutGatewayInterface;
use Xplaya\Core\Access\Contract\ListLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\RelationButtonLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\RelationGatewayInterface;
use Xplaya\Core\Access\Contract\SmallDetailLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\SmallListLayoutGatewayInterface;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Schema\CompositeEntityMetaProvider;
use Xplaya\Core\Schema\DbEntityMetaProvider;
use Xplaya\Core\Schema\Definition\TaskDefinition;
use Xplaya\Core\Schema\Definition\LabelDefinition;
use Xplaya\Core\Schema\EntityRegistry;

/**
 * The merge that puts EntityRegistry (code) and
 * DbEntityMetaProvider (entity_definition rows) behind one
 * EntityMetaProviderInterface. PHP puro - same style as EntityRegistryTest
 * and DbEntityMetaProviderTest, no container and no database.
 *
 * Usaba AccountDefinition como el ejemplo de entidad de código - dejó de
 * existir cuando Account pasó a ser una entidad de usuario
 * (database/schema.sql, sección 5c). TaskDefinition la reemplaza: nada acá
 * prueba algo específico de Account, solo el mecanismo genérico de merge.
 */
final class CompositeEntityMetaProviderTest extends TestCase
{
    private function fakeGateway(array $entities, array $fieldsByEntityId = []): EntityDefinitionGatewayInterface
    {
        return new class($entities, $fieldsByEntityId) implements EntityDefinitionGatewayInterface {
            public function __construct(
                private readonly array $entities,
                private readonly array $fieldsByEntityId,
            ) {
            }

            public function findReadyEntities(): array
            {
                return $this->entities;
            }

            public function findReadyFields(string $entityDefinitionId): array
            {
                return $this->fieldsByEntityId[$entityDefinitionId] ?? [];
            }
        };
    }

    /** Nunca configura fórmulas en estos tests - siempre vacío. */
    private function fakeFormulas(): EntityFormulaGatewayInterface
    {
        return new class implements EntityFormulaGatewayInterface {
            public function findAll(): array
            {
                return [];
            }

            public function setFormula(string $entityName, ?string $formula): void
            {
            }
        };
    }

    /** Nunca guarda un layout administrable en estos tests - siempre vacío (fallback trivial en todos los casos). */
    private function fakeLayouts(): LayoutGatewayInterface
    {
        return new class implements LayoutGatewayInterface {
            public function findAll(): array
            {
                return [];
            }

            public function save(string $entityName, array $rows): void
            {
            }
        };
    }

    /**
     * Columnas configurables de la vista lista (B040) - vacío salvo que un
     * test pase $columnsByEntity, mismo criterio que fakeGateway().
     *
     * @param array<string, array<int, string>> $columnsByEntity
     */
    private function fakeListLayouts(array $columnsByEntity = []): ListLayoutGatewayInterface
    {
        return new class($columnsByEntity) implements ListLayoutGatewayInterface {
            public function __construct(private readonly array $columnsByEntity)
            {
            }

            public function findAll(): array
            {
                return $this->columnsByEntity;
            }

            public function save(string $entityName, array $columns): void
            {
            }
        };
    }

    /**
     * Columnas compactas (B041, tabla del hijo en la vista del padre) -
     * vacío salvo que un test pase $columnsByEntity, mismo criterio que
     * fakeListLayouts().
     *
     * @param array<string, array<int, string>> $columnsByEntity
     */
    private function fakeSmallListLayouts(array $columnsByEntity = []): SmallListLayoutGatewayInterface
    {
        return new class($columnsByEntity) implements SmallListLayoutGatewayInterface {
            public function __construct(private readonly array $columnsByEntity)
            {
            }

            public function findAll(): array
            {
                // Forma actual del contrato: columnas + los dos flags globales (B048), sin excepciones aquí.
                return array_map(
                    static fn (array $columns): array => ['columns' => $columns, 'showCreateButton' => null, 'showAttachButton' => null],
                    $this->columnsByEntity,
                );
            }

            public function save(string $entityName, array $columns, ?bool $showCreateButton = null, ?bool $showAttachButton = null): void
            {
            }
        };
    }

    /** Nunca guarda un detalle compacto (B041) en estos tests - siempre vacío (fallback automático en todos los casos). */
    private function fakeSmallDetailLayouts(): SmallDetailLayoutGatewayInterface
    {
        return new class implements SmallDetailLayoutGatewayInterface {
            public function findAll(): array
            {
                return [];
            }

            public function save(string $entityName, array $rows): void
            {
            }
        };
    }

    /**
     * B042: CompositeEntityMetaProvider::$cache real (no un fake) - ArrayAdapter
     * es la propia implementacion en memoria de Symfony, sin tocar disco, la
     * misma que Symfony recomienda para tests. Una instancia nueva por
     * llamada (igual que cualquier otro fake de este archivo) para que
     * ningun test filtre su cache al siguiente.
     */
    private function fakeCache(): ArrayAdapter
    {
        return new ArrayAdapter();
    }

    private function dbProvider(EntityDefinitionGatewayInterface $gateway): DbEntityMetaProvider
    {
        return new DbEntityMetaProvider($gateway, $this->fakeEnumValues());
    }

    /** Ninguno de estos tests define campos enum con catálogo: siempre vacío. */
    private function fakeEnumValues(): FieldEnumValueGatewayInterface
    {
        return new class implements FieldEnumValueGatewayInterface {
            public function findAllActive(): array
            {
                return [];
            }

            public function valuesForField(string $fieldDefinitionId): array
            {
                return [];
            }

            public function valueExistsForField(string $fieldDefinitionId, string $value): bool
            {
                return false;
            }

            public function insertValue(string $id, string $fieldDefinitionId, string $value, string $label, int $sortOrder, ?string $color = null): void
            {
            }

            public function updateValueColor(string $id, ?string $color): void
            {
            }

            public function updateValueLabel(string $id, string $label): void
            {
            }

            public function deleteValue(string $id): void
            {
            }
        };
    }

    /** Ningún test configura excepciones de botones de relación: siempre vacío. */
    private function fakeRelationButtonLayouts(): RelationButtonLayoutGatewayInterface
    {
        return new class implements RelationButtonLayoutGatewayInterface {
            public function findAll(): array
            {
                return [];
            }

            public function saveAll(string $parentEntity, array $settingsByRelationName): void
            {
            }
        };
    }

    /** Nunca declara relaciones en estos tests - siempre vacío. */
    private function fakeRelations(): RelationGatewayInterface
    {
        return new class implements RelationGatewayInterface {
            public function findAll(): array
            {
                return [];
            }

            public function insert(
                string $id,
                string $manyEntity,
                string $oneEntity,
                string $belongsToName,
                string $hasManyName,
                string $fkColumn,
            ): void {
            }

            public function insertManyToMany(
                string $id,
                string $entityA,
                string $relationNameOnA,
                string $entityB,
                string $relationNameOnB,
                string $viaTable,
            ): void {
            }

            public function insertOneToOne(
                string $id,
                string $manyEntity,
                string $oneEntity,
                string $belongsToName,
                string $hasOneName,
                string $fkColumn,
            ): void {
            }

            public function findBetween(string $entityA, string $entityB): ?array
            {
                return null;
            }

            public function findByName(string $entity, string $relationName): ?array
            {
                return null;
            }

            public function delete(string $id): void
            {
            }
        };
    }

    public function test_code_and_database_entities_both_resolve_through_the_same_interface(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([
                ['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => false, 'supportsTeamScope' => false],
            ])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        self::assertTrue($composite->has('Task'));
        self::assertTrue($composite->has('Vendor'));
        self::assertSame(['Task', 'Vendor'], array_keys($composite->all()));
    }

    /**
     * Un administrador puede abrir una entidad de codigo a
     * personalizacion (SchemaSynchronizer::enableCustomization()), lo que
     * le da una fila en entity_definition CON EL MISMO NOMBRE que ya usa
     * EntityRegistry - a proposito, no por accidente (createEntity() sigue
     * rechazando ese nombre para una entidad NUEVA, ver el docblock de
     * CompositeEntityMetaProvider). all() ya no lo trata como un choque
     * genuino - fusiona los campos extra de la fila de base de datos sobre
     * el EntityMeta de codigo en vez de tirar. Este test reemplaza a uno
     * viejo que esperaba \LogicException aca: ese comportamiento quedo
     * obsoleto el dia que se agrego el merge, y el test nunca se
     * actualizo para reflejarlo.
     */
    public function test_a_database_entity_reusing_a_code_entity_name_merges_extra_fields(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway(
                [['id' => 'ent-1', 'name' => 'Task', 'tableName' => 'task_v2', 'supportsOwnScope' => false, 'supportsTeamScope' => false]],
                ['ent-1' => [
                    ['logicalName' => 'taxId', 'column' => 'tax_id', 'type' => 'string', 'nullable' => true, 'isPersonalData' => false],
                ]],
            )),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        $task = $composite->get('Task');

        self::assertNotNull($task->fieldByLogicalName('name'), 'los campos de codigo no se pierden en el merge');

        $taxId = $task->fieldByLogicalName('taxId');
        self::assertNotNull($taxId, 'el campo agregado por enableCustomization() se fusiona sobre el EntityMeta de codigo');
        self::assertContains('taxId', $task->layout->listFields);
        self::assertContains('taxId', $task->layout->detailFields);
    }

    /**
     * Un campo extra con el nombre de un campo que el código ya declara lo
     * REEMPLAZA en su misma posición (así un Enum nativo de código pasa a
     * ser administrable): no queda duplicado ni se mueve en los layouts.
     */
    public function test_an_extra_field_with_a_code_field_name_replaces_it_in_place(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway(
                [['id' => 'ent-1', 'name' => 'Task', 'tableName' => 'task', 'supportsOwnScope' => true, 'supportsTeamScope' => true]],
                ['ent-1' => [
                    ['logicalName' => 'status', 'column' => 'status', 'type' => 'enum', 'nullable' => false, 'isPersonalData' => false],
                ]],
            )),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        $before = (new EntityRegistry([new TaskDefinition()]))->get('Task');
        $task = $composite->get('Task');

        $names = array_map(static fn ($f) => $f->logicalName, $task->fields);
        self::assertSame(1, count(array_keys($names, 'status', true)), 'status no queda duplicado');
        self::assertSame(
            array_search('status', array_map(static fn ($f) => $f->logicalName, $before->fields), true),
            array_search('status', $names, true),
            'status conserva su posición',
        );
        self::assertSame($before->layout->listFields, $task->layout->listFields, 'los layouts no cambian');
        self::assertSame($before->layout->detailFields, $task->layout->detailFields);
    }

    /**
     * Mismo escenario que arriba (una entidad de código con extraFields
     * fusionados vía enableCustomization()), pero con un ancho de columna
     * ya configurado en layout/list - withExtraFields() es uno de los
     * métodos que NO reconstruye listFields desde cero (le antepone
     * $extraNames al que ya trae), así que tiene que reenviar
     * $meta->layout->listColumnWidths tal cual, no perderlo como pasó una
     * vez con $editableByDefault (ver el test de arriba sobre ese bug).
     */
    public function test_extra_fields_do_not_drop_an_already_configured_list_column_width(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway(
                [['id' => 'ent-1', 'name' => 'Task', 'tableName' => 'task_v2', 'supportsOwnScope' => false, 'supportsTeamScope' => false]],
                ['ent-1' => [
                    ['logicalName' => 'taxId', 'column' => 'tax_id', 'type' => 'string', 'nullable' => true, 'isPersonalData' => false],
                ]],
            )),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(['Task' => [
                ['field' => 'name', 'width' => '120px'],
            ]]),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        $task = $composite->get('Task');

        // Un layout/list guardado REEMPLAZA la lista entera (ver test_list_layout_columns_replace_list_fields_entirely):
        // el campo agregado no entra a la lista, pero el ancho configurado de "name" sí sobrevive.
        self::assertSame(['name'], $task->layout->listFields, 'el layout/list guardado define las columnas de la lista');
        self::assertSame(['name' => '120px'], $task->layout->listColumnWidths, 'el ancho de "name" configurado en layout/list sobrevive el merge de extraFields');
    }

    /**
     * (B039) Bug real que Cristian encontró probando en vivo: las siete
     * funciones with*() de esta clase reconstruyen un EntityMeta entero
     * desde cero - agregar EntityMeta::$editableByDefault sin threadearlo
     * en cada una lo resetea en silencio a `false` (su default) apenas
     * CUALQUIERA de las siete corre, sin importar lo que
     * LabelDefinition::editableByDefault() diga en código. Este test hace
     * pasar a Label por las SIETE transformaciones a la vez (extra
     * fields, fórmula, relación, layout de detalle, columnas de lista,
     * columnas compactas, detalle compacto) para que agregar una octava
     * en el futuro sin actualizarla acá reviente este test, no un reporte
     * en producción.
     */
    public function test_a_code_defined_entitys_editable_by_default_survives_every_wither_transformation(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new LabelDefinition()]),
            $this->dbProvider($this->fakeGateway(
                [['id' => 'ent-1', 'name' => 'Label', 'tableName' => 'label_v2', 'supportsOwnScope' => false, 'supportsTeamScope' => false]],
                ['ent-1' => [
                    ['logicalName' => 'notes', 'column' => 'notes', 'type' => 'string', 'nullable' => true, 'isPersonalData' => false],
                ]],
            )),
            new class implements EntityFormulaGatewayInterface {
                public function findAll(): array
                {
                    return ['Label' => 'notes: labelKey'];
                }

                public function setFormula(string $entityName, ?string $formula): void
                {
                }
            },
            new class implements RelationGatewayInterface {
                public function findAll(): array
                {
                    return [[
                        'manyEntity' => 'Label',
                        'oneEntity' => 'Ghost',
                        'belongsToName' => 'ghost',
                        'hasManyName' => 'labels',
                        'fkColumn' => 'ghost_id',
                        'relationType' => 'ManyToOne',
                        'viaTable' => null,
                    ]];
                }

                public function insert(string $id, string $manyEntity, string $oneEntity, string $belongsToName, string $hasManyName, string $fkColumn): void
                {
                }

                public function insertManyToMany(string $id, string $entityA, string $relationNameOnA, string $entityB, string $relationNameOnB, string $viaTable): void
                {
                }

                public function insertOneToOne(string $id, string $manyEntity, string $oneEntity, string $belongsToName, string $hasOneName, string $fkColumn): void
                {
                }

                public function findBetween(string $entityA, string $entityB): ?array
                {
                    return null;
                }

                public function findByName(string $entity, string $relationName): ?array
                {
                    return null;
                }

                public function delete(string $id): void
                {
                }
            },
            new class implements LayoutGatewayInterface {
                public function findAll(): array
                {
                    return ['Label' => [['cells' => [['type' => 'field', 'name' => 'labelKey', 'width' => 12]]]]];
                }

                public function save(string $entityName, array $rows): void
                {
                }
            },
            $this->fakeListLayouts(['Label' => ['labelKey', 'label']]),
            $this->fakeSmallListLayouts(['Label' => ['labelKey']]),
            new class implements SmallDetailLayoutGatewayInterface {
                public function findAll(): array
                {
                    return ['Label' => [['cells' => [['type' => 'field', 'name' => 'labelKey', 'width' => 12]]]]];
                }

                public function save(string $entityName, array $rows): void
                {
                }
            },
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        self::assertTrue($composite->get('Label')->editableByDefault, 'editableByDefault no debe perderse al pasar por ninguna de las siete transformaciones with*()');
        self::assertFalse($composite->get('Label')->recordsHistory, 'recordsHistory no debe perderse al pasar por ninguna de las transformaciones with*()');
    }

    /**
     * Mismo motivo que la prueba de arriba: cada with*() reconstruye el
     * EntityMeta propiedad por propiedad, y olvidar una la pierde sin
     * ningún error. Acá la entidad pasa por TODAS las transformaciones y
     * por el paso final que le agrega sus dependencias, y las dos cosas
     * (la propiedad nueva y las anteriores) tienen que sobrevivir.
     */
    public function test_field_dependencies_are_attached_and_survive_every_transformation(): void
    {
        $dependencies = new class implements \Xplaya\Core\Access\Contract\FieldDependencyGatewayInterface {
            public function findAll(): array
            {
                return ['Label' => [[
                    'targetField' => 'label',
                    'effect' => 'required',
                    'controllerField' => 'locale',
                    'operator' => 'notEmpty',
                    'values' => [],
                ]]];
            }

            public function replaceForEntity(string $entityName, array $rules): void
            {
            }
        };

        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new LabelDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
            fieldDependencies: $dependencies,
        );

        $label = $composite->get('Label');

        self::assertCount(1, $label->fieldDependencies);
        self::assertSame('label', $label->fieldDependencies[0]->targetField);
        self::assertTrue($label->editableByDefault);
    }

    public function test_an_entity_in_neither_source_is_unknown(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        $this->expectException(UnknownEntityException::class);
        $composite->get('NotAnEntity');
    }

    public function test_meta_is_memoised_not_rebuilt_on_every_call(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        self::assertSame($composite->get('Task'), $composite->get('Task'));
    
}

    /**
     * B040: una fila en xplaya_entity_list_layout reemplaza ENTERO el
     * listFields que la entidad ya traía (a diferencia de withExtraFields(),
     * que solo agrega) - detailFields queda intacto, porque son
     * independientes (Access\Meta\Layout).
     */
    public function test_the_pinned_list_order_follows_the_saved_priority(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(['Task' => [
                ['field' => 'name', 'sort' => 'asc', 'sortPosition' => 2],
                ['field' => 'assignedUserId', 'sort' => 'desc', 'sortPosition' => 1],
            ]]),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        self::assertSame(['assignedUserId' => 'desc', 'name' => 'asc'], $composite->get('Task')->layout->listSort);
        self::assertSame([], $composite->get('Task')->layout->smallListSort);
    }

    public function test_list_layout_columns_replace_list_fields_entirely(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(['Task' => ['name', 'assignedUserId']]),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        $task = $composite->get('Task');

        self::assertSame(['name', 'assignedUserId'], $task->layout->listFields);
        self::assertNotSame($task->layout->listFields, $task->layout->detailFields);
    }

    /**
     * Pedido de Cristian, con capturas: la cabecera y los datos del picker
     * de registros relacionados no quedaban alineados en columnas
     * iguales, ni ya siendo CSS grid - EspoCRM resuelve esto con un ancho
     * explícito por columna en % o px. Cada elemento de la columna
     * guardada ahora puede ser `array{field, width}` en vez de un simple
     * string (ver CompositeEntityMetaProvider::splitColumnsAndWidths()).
     */
    public function test_list_layout_columns_with_explicit_widths_populate_column_widths(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(['Task' => [
                ['field' => 'name', 'width' => '120px'],
                ['field' => 'assignedUserId', 'width' => null],
            ]]),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        $task = $composite->get('Task');

        self::assertSame(['name', 'assignedUserId'], $task->layout->listFields);
        self::assertSame(['name' => '120px'], $task->layout->listColumnWidths, 'assignedUserId sin ancho explícito no entra al mapa - reparto proporcional, mismo comportamiento de siempre');
    }

    /** Una fila vieja (puro string, guardada ANTES de este pedido) y una nueva (con ancho) conviven sin migración de datos. */
    public function test_list_layout_columns_tolerate_mixed_string_and_width_record_shapes(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(['Task' => [
                'name',
                ['field' => 'assignedUserId', 'width' => '20%'],
            ]]),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        $task = $composite->get('Task');

        self::assertSame(['name', 'assignedUserId'], $task->layout->listFields);
        self::assertSame(['assignedUserId' => '20%'], $task->layout->listColumnWidths);
    }

    /** Una entidad sin fila en xplaya_entity_list_layout sigue viendo su listFields de siempre. */
    public function test_an_entity_without_a_list_layout_row_keeps_its_own_list_fields(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(['OtherEntity' => ['x']]),
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $this->fakeCache(),
        );

        $task = $composite->get('Task');

        self::assertSame(['name', 'status', 'dateEnd', 'assignedUserId'], $task->layout->listFields);
    }

    /**
     * B042: dos instancias de CompositeEntityMetaProvider que comparten el
     * mismo pool de cache (como pasaria entre dos requests HTTP distintos,
     * cada uno con su propio contenedor pero el mismo cache.app en disco)
     * NO deberian repetir la consulta a ListLayoutGatewayInterface::findAll()
     * - la segunda instancia tiene que resolver desde cache, no desde el
     * gateway. Un contador manual en vez de un mock de PHPUnit, mismo
     * criterio "PHP puro" que el resto de este archivo.
     */
    public function test_a_second_provider_sharing_the_same_cache_pool_does_not_repeat_the_query(): void
    {
        $countingListLayouts = new class implements ListLayoutGatewayInterface {
            public int $calls = 0;

            public function findAll(): array
            {
                ++$this->calls;

                return [];
            }

            public function save(string $entityName, array $columns): void
            {
            }
        };
        $sharedCache = $this->fakeCache();

        $first = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $countingListLayouts,
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $sharedCache,
        );
        $first->get('Task');
        self::assertSame(1, $countingListLayouts->calls, 'la primera instancia si consulta - todavia no hay nada en cache');

        $second = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $countingListLayouts,
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $sharedCache,
        );
        $second->get('Task');
        self::assertSame(1, $countingListLayouts->calls, 'la segunda instancia resuelve desde el cache compartido, no repite la consulta');

        $second->invalidate();
        $third = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            $this->dbProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $countingListLayouts,
            $this->fakeSmallListLayouts(),
            $this->fakeSmallDetailLayouts(),
            $this->fakeRelationButtonLayouts(),
            $sharedCache,
        );
        $third->get('Task');
        self::assertSame(2, $countingListLayouts->calls, 'invalidate() vacia el cache compartido - la proxima instancia vuelve a consultar');
    }
}

