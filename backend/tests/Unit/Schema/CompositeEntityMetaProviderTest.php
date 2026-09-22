<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Schema;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\EntityDefinitionGatewayInterface;
use Xplaya\Core\Access\Contract\EntityFormulaGatewayInterface;
use Xplaya\Core\Access\Contract\LayoutGatewayInterface;
use Xplaya\Core\Access\Contract\ListLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\RelationGatewayInterface;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Schema\CompositeEntityMetaProvider;
use Xplaya\Core\Schema\DbEntityMetaProvider;
use Xplaya\Core\Schema\Definition\TaskDefinition;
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

    /** Nunca declara relaciones en estos tests - siempre vacío. */
    private function fakeRelations(): RelationGatewayInterface
    {
        return new class implements RelationGatewayInterface {
            public function findAll(): array
            {
                return [];
            }

            public function existsBetween(string $entityA, string $entityB): bool
            {
                return false;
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
        };
    }

    public function test_code_and_database_entities_both_resolve_through_the_same_interface(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            new DbEntityMetaProvider($this->fakeGateway([
                ['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => false, 'supportsTeamScope' => false],
            ])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(),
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
            new DbEntityMetaProvider($this->fakeGateway(
                [['id' => 'ent-1', 'name' => 'Task', 'tableName' => 'task_v2', 'supportsOwnScope' => false, 'supportsTeamScope' => false]],
                ['ent-1' => [
                    ['logicalName' => 'taxId', 'column' => 'tax_id', 'type' => 'string', 'nullable' => true, 'isPersonalData' => false],
                ]],
            )),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(),
        );

        $task = $composite->get('Task');

        self::assertNotNull($task->fieldByLogicalName('name'), 'los campos de codigo no se pierden en el merge');

        $taxId = $task->fieldByLogicalName('taxId');
        self::assertNotNull($taxId, 'el campo agregado por enableCustomization() se fusiona sobre el EntityMeta de codigo');
        self::assertContains('taxId', $task->layout->listFields);
        self::assertContains('taxId', $task->layout->detailFields);
    }

    public function test_an_entity_in_neither_source_is_unknown(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            new DbEntityMetaProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(),
        );

        $this->expectException(UnknownEntityException::class);
        $composite->get('NotAnEntity');
    }

    public function test_meta_is_memoised_not_rebuilt_on_every_call(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            new DbEntityMetaProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(),
        );

        self::assertSame($composite->get('Task'), $composite->get('Task'));
    
}

    /**
     * B040: una fila en xplaya_entity_list_layout reemplaza ENTERO el
     * listFields que la entidad ya traía (a diferencia de withExtraFields(),
     * que solo agrega) - detailFields queda intacto, porque son
     * independientes (Access\Meta\Layout).
     */
    public function test_list_layout_columns_replace_list_fields_entirely(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            new DbEntityMetaProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(['Task' => ['name', 'assignedUserId']]),
        );

        $task = $composite->get('Task');

        self::assertSame(['name', 'assignedUserId'], $task->layout->listFields);
        self::assertNotSame($task->layout->listFields, $task->layout->detailFields);
    }

    /** Una entidad sin fila en xplaya_entity_list_layout sigue viendo su listFields de siempre. */
    public function test_an_entity_without_a_list_layout_row_keeps_its_own_list_fields(): void
    {
        $composite = new CompositeEntityMetaProvider(
            new EntityRegistry([new TaskDefinition()]),
            new DbEntityMetaProvider($this->fakeGateway([])),
            $this->fakeFormulas(),
            $this->fakeRelations(),
            $this->fakeLayouts(),
            $this->fakeListLayouts(['OtherEntity' => ['x']]),
        );

        $task = $composite->get('Task');

        self::assertSame(['name', 'status', 'dateEnd', 'assignedUserId'], $task->layout->listFields);
    }
}

