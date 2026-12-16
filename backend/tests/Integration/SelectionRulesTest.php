<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Exception\SelectionRuleException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\Selection\SelectionCondition;
use Xplaya\Core\Access\Selection\SelectionGroup;
use Xplaya\Core\Access\Selection\SelectionOperator;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;
use Xplaya\Core\Admin\SelectionRuleAdministrator;

/**
 * Selection rules end to end: which records the picker offers and which
 * links a save accepts, per relation, with nested and/or conditions.
 */
final class SelectionRulesTest extends KernelTestCase
{
    private Connection $connection;
    private SchemaSynchronizer $synchronizer;
    private SelectionRuleAdministrator $rules;
    private DataAccessInterface $dataAccess;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->connection = $container->get('test.xplaya.connection');
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $this->rules = $container->get('test.xplaya.selection_rules');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = (string) file_get_contents($database . '/' . $file);
            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            $sql = preg_replace('/--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }

        $this->synchronizer->createEntity('Producto', 'producto');
        $this->synchronizer->createEntity('Venta', 'venta');
        $this->synchronizer->createEntity('Cotizacion', 'cotizacion');
        $this->synchronizer->addField('Producto', 'activoVenta', 'activo_venta', FieldType::Bool, nullable: true);
        $this->synchronizer->addField('Producto', 'stock', 'stock', FieldType::Int, nullable: true);
        $this->synchronizer->createRelation('Venta', 'Producto', 'producto', 'ventas', 'producto_id');
        $this->synchronizer->createRelation('Cotizacion', 'Producto', 'producto', 'cotizaciones', 'producto_id');
    }

    private function onlyActive(bool $enforce = true, bool $default = true): string
    {
        return $this->rules->save(null, 'Producto', 'Activo para la venta', new SelectionGroup('and', [
            new SelectionCondition('activoVenta', SelectionOperator::Equals, ['1']),
        ]), $enforce, $default);
    }

    /** @return list<string> */
    private function offered(string $forEntity): array
    {
        $result = $this->dataAccess->searchLabel('Producto', '', $this->camila, 50, null, null, false, $forEntity, 'producto');

        return array_map(static fn (array $row): string => (string) $row['name'], $result->rows);
    }

    public function test_the_default_rule_filters_the_picker_of_a_relation_that_inherits(): void
    {
        $this->dataAccess->create('Producto', ['name' => 'Aceite', 'activoVenta' => true], $this->camila);
        $this->dataAccess->create('Producto', ['name' => 'Filtro', 'activoVenta' => false], $this->camila);
        $this->onlyActive();

        self::assertSame(['Aceite'], $this->offered('Venta'));
    }

    public function test_a_relation_can_opt_out_and_see_every_product(): void
    {
        $this->dataAccess->create('Producto', ['name' => 'Aceite', 'activoVenta' => true], $this->camila);
        $this->dataAccess->create('Producto', ['name' => 'Filtro', 'activoVenta' => false], $this->camila);
        $this->onlyActive();
        $this->rules->saveChoices('Cotizacion', ['producto' => ['mode' => 'none', 'ruleId' => null]]);

        self::assertEqualsCanonicalizing(['Aceite', 'Filtro'], $this->offered('Cotizacion'));
        self::assertSame(['Aceite'], $this->offered('Venta'));
    }

    public function test_a_relation_can_use_a_rule_other_than_the_default(): void
    {
        $this->dataAccess->create('Producto', ['name' => 'Aceite', 'activoVenta' => true, 'stock' => 0], $this->camila);
        $this->dataAccess->create('Producto', ['name' => 'Filtro', 'activoVenta' => true, 'stock' => 5], $this->camila);
        $this->onlyActive();
        $inStock = $this->rules->save(null, 'Producto', 'Con stock', new SelectionGroup('and', [
            new SelectionCondition('stock', SelectionOperator::GreaterThan, ['0']),
        ]), true, false);
        $this->rules->saveChoices('Cotizacion', ['producto' => ['mode' => 'rule', 'ruleId' => $inStock]]);

        self::assertSame(['Filtro'], $this->offered('Cotizacion'));
        self::assertEqualsCanonicalizing(['Aceite', 'Filtro'], $this->offered('Venta'));
    }

    public function test_nested_or_groups_combine_with_and(): void
    {
        $this->dataAccess->create('Producto', ['name' => 'A', 'activoVenta' => true, 'stock' => 0], $this->camila);
        $this->dataAccess->create('Producto', ['name' => 'B', 'activoVenta' => true, 'stock' => 9], $this->camila);
        $this->dataAccess->create('Producto', ['name' => 'C', 'activoVenta' => false, 'stock' => 9], $this->camila);
        $this->rules->save(null, 'Producto', 'Mixta', new SelectionGroup('and', [
            new SelectionCondition('activoVenta', SelectionOperator::Equals, ['1']),
            new SelectionGroup('or', [
                new SelectionCondition('stock', SelectionOperator::GreaterThan, ['5']),
                new SelectionCondition('name', SelectionOperator::Equals, ['A']),
            ]),
        ]), true, true);

        self::assertEqualsCanonicalizing(['A', 'B'], $this->offered('Venta'));
    }

    public function test_saving_rejects_a_product_that_does_not_meet_the_rule_but_only_when_enforced(): void
    {
        $bad = $this->dataAccess->create('Producto', ['name' => 'Filtro', 'activoVenta' => false], $this->camila);
        $good = $this->dataAccess->create('Producto', ['name' => 'Aceite', 'activoVenta' => true], $this->camila);
        $ruleId = $this->onlyActive();

        $this->dataAccess->create('Venta', ['name' => 'V1', 'productoId' => $good], $this->camila);
        try {
            $this->dataAccess->create('Venta', ['name' => 'V2', 'productoId' => $bad], $this->camila);
            self::fail('Debió rechazar el producto fuera de la regla.');
        } catch (SelectionRuleException) {
        }

        $this->rules->save($ruleId, 'Producto', 'Activo para la venta', new SelectionGroup('and', [
            new SelectionCondition('activoVenta', SelectionOperator::Equals, ['1']),
        ]), false, true);
        $id = $this->dataAccess->create('Venta', ['name' => 'V3', 'productoId' => $bad], $this->camila);
        self::assertNotSame('', $id);
    }

    public function test_an_existing_link_survives_an_unrelated_edit_after_the_product_stops_qualifying(): void
    {
        $producto = $this->dataAccess->create('Producto', ['name' => 'Aceite', 'activoVenta' => true], $this->camila);
        $this->onlyActive();
        $venta = $this->dataAccess->create('Venta', ['name' => 'V1', 'productoId' => $producto], $this->camila);

        $this->dataAccess->update('Producto', $producto, ['activoVenta' => false], $this->camila);
        $this->dataAccess->update('Venta', $venta, ['name' => 'V1 editada', 'productoId' => $producto], $this->camila);

        self::assertSame('V1 editada', $this->dataAccess->find('Venta', $venta, $this->camila)['name']);
    }

    public function test_the_has_many_side_also_filters_and_rejects_attaching(): void
    {
        $bad = $this->dataAccess->create('Producto', ['name' => 'Filtro', 'activoVenta' => false], $this->camila);
        $good = $this->dataAccess->create('Producto', ['name' => 'Aceite', 'activoVenta' => true], $this->camila);
        $this->onlyActive();
        $this->synchronizer->createEntity('Marca', 'marca');
        $this->synchronizer->createRelation('Producto', 'Marca', 'marca', 'productos', 'marca_id');
        $venta = $this->dataAccess->create('Marca', ['name' => 'M1'], $this->camila);

        $result = $this->dataAccess->searchLabel('Producto', '', $this->camila, 50, 'Marca', $venta, true, 'Marca', 'productos');
        self::assertSame(['Aceite'], array_map(static fn (array $r): string => (string) $r['name'], $result->rows));

        $this->dataAccess->attachByForeignKey('Marca', $venta, 'productos', $good, $this->camila);
        $this->expectException(SelectionRuleException::class);
        $this->dataAccess->attachByForeignKey('Marca', $venta, 'productos', $bad, $this->camila);
    }

    public function test_attaching_several_products_in_a_row_from_the_has_many_side(): void
    {
        $this->onlyActive();
        $this->synchronizer->createEntity('Marca', 'marca');
        $this->synchronizer->createRelation('Producto', 'Marca', 'marca', 'productos', 'marca_id');
        $marca = $this->dataAccess->create('Marca', ['name' => 'M1'], $this->camila);
        $ids = [];
        foreach (['A', 'B', 'C'] as $n) {
            $ids[] = $this->dataAccess->create('Producto', ['name' => $n, 'activoVenta' => true], $this->camila);
        }
        foreach ($ids as $id) {
            $this->dataAccess->attachByForeignKey('Marca', $marca, 'productos', $id, $this->camila);
        }
        $rows = $this->dataAccess->relate('Marca', $marca, 'productos', new \Xplaya\Core\Access\Query\QueryCriteria(limit: 10), $this->camila);
        self::assertCount(3, $rows->rows);
    }

    public function test_a_show_dependency_does_not_stop_linking_from_the_other_side(): void
    {
        $this->synchronizer->createEntity('Marca', 'marca');
        $this->synchronizer->createRelation('Producto', 'Marca', 'marca', 'productos', 'marca_id');
        $this->synchronizer->addField('Producto', 'esServicio', 'es_servicio', FieldType::Bool, nullable: true);
        $this->synchronizer->setFieldDependencies('Producto', [
            ['targetField' => 'marcaId', 'effect' => 'visible', 'controllerField' => 'esServicio', 'operator' => 'equals', 'values' => ['0']],
        ]);
        $marca = $this->dataAccess->create('Marca', ['name' => 'M1'], $this->camila);
        $servicio = $this->dataAccess->create('Producto', ['name' => 'Servicio', 'esServicio' => true], $this->camila);
        $sinDato = $this->dataAccess->create('Producto', ['name' => 'Sin dato'], $this->camila);

        $this->dataAccess->attachByForeignKey('Marca', $marca, 'productos', $servicio, $this->camila);
        $this->dataAccess->attachByForeignKey('Marca', $marca, 'productos', $sinDato, $this->camila);

        $rows = $this->dataAccess->relate('Marca', $marca, 'productos', new \Xplaya\Core\Access\Query\QueryCriteria(limit: 10), $this->camila);
        self::assertCount(2, $rows->rows);
    }

    public function test_a_read_only_dependency_on_the_link_field_makes_linking_fail_visibly(): void
    {
        $this->synchronizer->createEntity('Marca', 'marca');
        $this->synchronizer->createRelation('Producto', 'Marca', 'marca', 'productos', 'marca_id');
        $this->synchronizer->addField('Producto', 'esServicio', 'es_servicio', FieldType::Bool, nullable: true);
        $this->synchronizer->setFieldDependencies('Producto', [
            ['targetField' => 'marcaId', 'effect' => 'readonly', 'controllerField' => 'esServicio', 'operator' => 'equals', 'values' => ['1']],
        ]);
        $marca = $this->dataAccess->create('Marca', ['name' => 'M1'], $this->camila);
        $servicio = $this->dataAccess->create('Producto', ['name' => 'Servicio', 'esServicio' => true], $this->camila);

        $this->expectException(\Xplaya\Core\Access\Exception\RelationLinkNotAppliedException::class);
        $this->dataAccess->attachByForeignKey('Marca', $marca, 'productos', $servicio, $this->camila);
    }

    public function test_comparable_fields_lists_the_entity_fields_by_logical_name(): void
    {
        $fields = $this->rules->comparableFields('Producto');

        self::assertSame(FieldType::Bool, $fields['activoVenta']);
        self::assertSame(FieldType::Int, $fields['stock']);
    }

    public function test_invalid_rules_are_rejected_before_saving(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->rules->save(null, 'Producto', 'Mala', new SelectionGroup('and', [
            new SelectionCondition('activoVenta', SelectionOperator::GreaterThan, ['1']),
        ]), true, false);
    }

    public function test_marking_a_rule_as_default_clears_the_flag_on_the_others(): void
    {
        $first = $this->onlyActive();
        $second = $this->rules->save(null, 'Producto', 'Con stock', new SelectionGroup('and', [
            new SelectionCondition('stock', SelectionOperator::GreaterThan, ['0']),
        ]), true, true);

        $byId = [];
        foreach ($this->rules->rulesFor('Producto') as $rule) {
            $byId[$rule->id] = $rule->isDefault;
        }
        self::assertFalse($byId[$first]);
        self::assertTrue($byId[$second]);
    }
}
