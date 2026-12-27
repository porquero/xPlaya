<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SetupIa\OperationResult;
use Xplaya\Core\Admin\SetupIa\PlanRun;
use Xplaya\Core\Admin\SetupIa\SetupPlan;
use Xplaya\Core\Admin\SetupIa\SetupPlanExecutor;
use Xplaya\Core\Admin\SetupIa\SetupPlanParser;

/**
 * Setup IA, ronda 2 (B050): SetupPlanExecutor ejecuta un plan completo,
 * operación por operación, contra una base real y a través del contenedor.
 * El plan de carnicería es el caso de la idea original: un inventario armado
 * sobre las piezas de xPlaya sin escribir código.
 *
 * Fixture reload copiado de FieldEnumValueTest::reloadFixtures().
 */
final class SetupPlanExecutorTest extends KernelTestCase
{
    private Connection $connection;
    private SetupPlanExecutor $executor;
    private EntityMetaProviderInterface $entities;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->executor = $container->get('test.xplaya.setup_plan_executor');
        $this->entities = $container->get(EntityMetaProviderInterface::class);

        $this->reloadFixtures();
        // The sample reports the system ships are not part of these scenarios.
        $this->connection->executeStatement('DELETE FROM xplaya_report_placement');
        $this->connection->executeStatement('DELETE FROM xplaya_report');
    }

    private function reloadFixtures(): void
    {
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }

            foreach ((new \Xplaya\Core\Access\Migration\SqlStatementSplitter())->split($sql) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }

        $this->entities->invalidate();
    }

    /** @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $ops */
    private function plan(array $ops): SetupPlan
    {
        $json = json_encode([
            'version' => 1,
            'resumen' => 'plan de prueba',
            'operaciones' => array_map(
                static fn (array $o): array => ['id' => $o[0], 'op' => $o[1], 'motivo' => 'prueba', 'args' => (object) $o[2]],
                $ops,
            ),
            'supuestos' => [],
            'noSoportado' => [],
        ], JSON_THROW_ON_ERROR);

        $parsed = (new SetupPlanParser())->parse($json);
        self::assertNotNull($parsed->plan, 'el plan de prueba debe pasar el parser');

        return $parsed->plan;
    }

    /** @return array<int, array{0: string, 1: string, 2: array<string, mixed>}> */
    private function butcherShopOps(): array
    {
        $currencyLine = "precioVentaConvertido: related(\"precioVentaMonedaId\") ? precioVenta * related(\"precioVentaMonedaId\")['tasaConversion'] : null";

        return [
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'producto', 'label' => 'Producto', 'labelPlural' => 'Productos']],
            ['op2', 'addField', ['entity' => 'Producto', 'name' => 'categoria', 'column' => 'categoria', 'type' => 'enum', 'label' => 'Categoría']],
            ['op3', 'addEnumValue', ['entity' => 'Producto', 'field' => 'categoria', 'value' => 'res', 'label' => 'Res']],
            ['op4', 'addEnumValue', ['entity' => 'Producto', 'field' => 'categoria', 'value' => 'cerdo', 'label' => 'Cerdo']],
            ['op5', 'addField', ['entity' => 'Producto', 'name' => 'stockKg', 'column' => 'stock_kg', 'type' => 'decimal', 'nullable' => false, 'default' => '0', 'label' => 'Stock (kg)']],
            ['op6', 'addCurrencyField', ['entity' => 'Producto', 'baseName' => 'precioVenta', 'baseColumn' => 'precio_venta', 'label' => 'Precio de venta']],
            ['op7', 'createEntity', ['name' => 'Proveedor', 'table' => 'proveedor']],
            ['op8', 'addField', ['entity' => 'Proveedor', 'name' => 'telefono', 'column' => 'telefono', 'type' => 'phone']],
            ['op9', 'createRelation', ['manyEntity' => 'Producto', 'oneEntity' => 'Proveedor', 'belongsToName' => 'proveedor', 'hasManyName' => 'productos', 'fkColumn' => 'proveedor_id']],
            ['op10', 'setEntityFormula', ['entity' => 'Producto', 'script' => $currencyLine . "\ndetail: upper(name)"]],
            ['op11', 'setListColumns', ['entity' => 'Producto', 'columns' => ['name', 'categoria', 'stockKg', 'precioVenta'], 'widths' => ['name' => '40%']]],
            ['op12', 'setDetailLayout', ['entity' => 'Producto', 'rows' => [
                ['cells' => [['type' => 'field', 'name' => 'name', 'width' => 6], ['type' => 'field', 'name' => 'categoria', 'width' => 6]]],
                ['cells' => [['type' => 'field', 'name' => 'stockKg', 'width' => 6], ['type' => 'field', 'name' => 'precioVenta', 'width' => 6]]],
            ]]],
        ];
    }

    private function runToEnd(PlanRun $run): PlanRun
    {
        for ($guard = 0; $guard < 100 && !$run->isFinished() && $run->failure() === null; ++$guard) {
            $run = $this->executor->step($run);
        }

        return $run;
    }

    /** @return array<string, string> id => estado, para mostrar algo útil si el test falla */
    private static function statuses(PlanRun $run): array
    {
        $out = [];
        foreach ($run->plan->operations as $op) {
            $result = $run->resultOf($op->id);
            $out[$op->id] = $run->statusOf($op->id) . ($result !== null && !$result->isDone() ? ' — ' . $result->message : '');
        }

        return $out;
    }

    public function test_a_file_field_is_created_nullable_with_the_file_type(): void
    {
        $run = $this->runToEnd(new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Evidencia', 'table' => 'evidencia']],
            ['op2', 'addField', ['entity' => 'Evidencia', 'name' => 'foto', 'column' => 'foto', 'type' => 'file']],
        ])));

        self::assertTrue($run->isFinished(), json_encode(self::statuses($run), JSON_UNESCAPED_UNICODE) ?: '');
        $field = $this->entities->get('Evidencia')->fieldByLogicalName('foto');
        self::assertNotNull($field);
        self::assertSame(\Xplaya\Core\Access\Meta\FieldType::File, $field->type);
        self::assertTrue($field->nullable);
    }

    public function test_an_actions_field_is_created_with_its_extra_columns(): void
    {
        $run = $this->runToEnd(new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Solicitud', 'table' => 'solicitud']],
            ['op2', 'addField', ['entity' => 'Solicitud', 'name' => 'acciones', 'column' => 'acciones', 'type' => 'actions', 'extraColumns' => "color,Color\nvalue,Valor,number"]],
        ])));

        self::assertTrue($run->isFinished(), json_encode(self::statuses($run), JSON_UNESCAPED_UNICODE) ?: '');
        $field = $this->entities->get('Solicitud')->fieldByLogicalName('acciones');
        self::assertNotNull($field);
        self::assertTrue($field->matrixActions);
        self::assertSame(['code', 'label', 'selected', 'color', 'value', 'title'], array_map(static fn ($c) => $c->name, $field->matrixColumns));
    }

    public function test_butcher_shop_plan_runs_end_to_end(): void
    {
        $run = $this->runToEnd(new PlanRun($this->plan($this->butcherShopOps())));

        self::assertTrue($run->isFinished(), json_encode(self::statuses($run), JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame(12, $run->doneCount());

        $producto = $this->entities->get('Producto');
        self::assertNotNull($producto->fieldByLogicalName('categoria'));
        self::assertCount(2, $producto->fieldByLogicalName('categoria')->enumOptions);
        self::assertNotNull($producto->fieldByLogicalName('stockKg'));
        self::assertNotNull($producto->fieldByLogicalName('precioVenta'));
        self::assertNotNull($producto->fieldByLogicalName('precioVentaMonedaId'));
        self::assertNotNull($producto->fieldByLogicalName('precioVentaConvertido'));
        self::assertNotNull($producto->fieldByLogicalName('proveedorId'));
        self::assertNotNull($producto->relation('proveedor'));
        self::assertStringContainsString('precioVentaConvertido', (string) $producto->formula);
        self::assertStringContainsString('upper(name)', (string) $producto->formula);
        self::assertSame(['name', 'categoria', 'stockKg', 'precioVenta'], $producto->layout->listFields);

        $proveedor = $this->entities->get('Proveedor');
        self::assertNotNull($proveedor->fieldByLogicalName('telefono'));
        self::assertNotNull($proveedor->relation('productos'));
    }

    /** @return array<int, array{0: string, 1: string, 2: array<string, mixed>}> */
    private function salesWithRuleOps(): array
    {
        return [
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
            ['op2', 'addField', ['entity' => 'Producto', 'name' => 'stock', 'column' => 'stock', 'type' => 'decimal']],
            ['op3', 'createEntity', ['name' => 'Venta', 'table' => 'venta']],
            ['op4', 'addField', ['entity' => 'Venta', 'name' => 'estado', 'column' => 'estado', 'type' => 'string']],
            ['op5', 'createEntity', ['name' => 'Linea', 'table' => 'linea']],
            ['op6', 'addField', ['entity' => 'Linea', 'name' => 'cantidad', 'column' => 'cantidad', 'type' => 'decimal']],
            ['op7', 'createRelation', ['manyEntity' => 'Linea', 'oneEntity' => 'Venta', 'belongsToName' => 'venta', 'hasManyName' => 'lineas', 'fkColumn' => 'venta_id']],
            ['op8', 'createRelation', ['manyEntity' => 'Linea', 'oneEntity' => 'Producto', 'belongsToName' => 'producto', 'hasManyName' => 'lineas', 'fkColumn' => 'producto_id']],
            ['op9', 'addAutomationRule', [
                'entity' => 'Venta',
                'name' => 'Venta pagada rebaja stock',
                'event' => 'afterUpdate',
                'conditions' => [
                    ['field' => 'estado', 'operator' => 'equals', 'value' => 'Pagada'],
                    ['field' => 'estado', 'operator' => 'changed'],
                ],
                'actions' => [
                    ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                        ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad'],
                    ]],
                ],
            ]],
        ];
    }

    public function test_a_plan_that_creates_the_entities_and_the_rule_runs_and_the_rule_works(): void
    {
        $run = $this->runToEnd(new PlanRun($this->plan($this->salesWithRuleOps())));

        self::assertTrue($run->isFinished(), json_encode(self::statuses($run), JSON_UNESCAPED_UNICODE) ?: '');

        $rule = $this->connection->fetchAssociative('SELECT name, entity_name, event, execution_mode, origin, is_active FROM xplaya_automation_rule WHERE entity_name = ?', ['Venta']);
        self::assertSame(['Venta pagada rebaja stock', 'Venta', 'afterUpdate', 'atomic', 'setupIa', 1], [
            $rule['name'], $rule['entity_name'], $rule['event'], $rule['execution_mode'], $rule['origin'], (int) $rule['is_active'],
        ]);

        $dataAccess = self::getContainer()->get(\Xplaya\Core\Access\Contract\DataAccessInterface::class);
        $user = new \Xplaya\Core\Access\UserContext('user-camila', ['role-admin'], [], \Xplaya\Core\Access\Permission\UserType::Regular);
        $product = $dataAccess->create('Producto', ['name' => 'Pan', 'stock' => 10], $user);
        $sale = $dataAccess->create('Venta', ['name' => 'V1', 'estado' => 'Borrador'], $user);
        $dataAccess->create('Linea', ['name' => 'L1', 'cantidad' => 4, 'ventaId' => $sale, 'productoId' => $product], $user);

        $dataAccess->update('Venta', $sale, ['estado' => 'Pagada'], $user);

        self::assertEqualsWithDelta(6.0, (float) $this->connection->fetchOne('SELECT stock FROM xplaya_producto WHERE id = ?', [$product]), 0.0001);
    }

    public function test_a_plan_can_define_field_dependencies_and_they_are_enforced(): void
    {
        $run = $this->runToEnd(new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Reclamo', 'table' => 'reclamo']],
            ['op2', 'addField', ['entity' => 'Reclamo', 'name' => 'estado', 'column' => 'estado', 'type' => 'enum']],
            ['op3', 'addEnumValue', ['entity' => 'Reclamo', 'field' => 'estado', 'value' => 'rechazado', 'label' => 'Rechazado']],
            ['op4', 'addEnumValue', ['entity' => 'Reclamo', 'field' => 'estado', 'value' => 'abierto', 'label' => 'Abierto']],
            ['op5', 'addField', ['entity' => 'Reclamo', 'name' => 'motivo', 'column' => 'motivo', 'type' => 'string']],
            ['op6', 'setFieldDependencies', ['entity' => 'Reclamo', 'rules' => [
                ['field' => 'motivo', 'effect' => 'required', 'whenField' => 'estado', 'operator' => 'equals', 'values' => ['rechazado']],
                ['field' => 'motivo', 'effect' => 'readonly', 'whenField' => 'estado', 'operator' => 'equals', 'values' => ['abierto']],
            ]]],
            ['op7', 'addField', ['entity' => 'Reclamo', 'name' => 'total', 'column' => 'total', 'type' => 'decimal']],
            ['op8', 'setFieldReadOnly', ['entity' => 'Reclamo', 'field' => 'total', 'readOnly' => true]],
        ])));

        self::assertTrue($run->isFinished(), json_encode(self::statuses($run), JSON_UNESCAPED_UNICODE) ?: '');

        $dataAccess = self::getContainer()->get(\Xplaya\Core\Access\Contract\DataAccessInterface::class);
        $user = new \Xplaya\Core\Access\UserContext('user-camila', ['role-admin'], [], \Xplaya\Core\Access\Permission\UserType::Regular);

        $dataAccess->create('Reclamo', ['estado' => 'abierto'], $user);

        self::assertTrue(self::getContainer()->get(\Xplaya\Core\Access\Contract\EntityMetaProviderInterface::class)->get('Reclamo')->fieldByLogicalName('total')?->readOnly);

        $this->expectException(\Xplaya\Core\Access\Exception\ConditionalRequiredFieldException::class);
        $dataAccess->create('Reclamo', ['estado' => 'rechazado'], $user);
    }

    public function test_a_rule_that_does_not_fit_the_real_schema_fails_its_operation_and_saves_nothing(): void
    {
        $ops = $this->salesWithRuleOps();
        $ops[8][2]['actions'][0]['actions'][0]['field'] = 'existencias';

        $run = $this->runToEnd(new PlanRun($this->plan($ops)));

        self::assertSame('op9', $run->failure()?->operationId);
        self::assertStringContainsString('existencias', (string) $run->failure()?->message);
        // The system's own base rules are not the plan's: count only the rules a plan could have saved.
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_automation_rule WHERE id NOT LIKE 'rule-task-%'"));
    }

    public function test_a_plan_can_create_an_entity_and_its_print_template(): void
    {
        $run = $this->runToEnd(new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Venta', 'table' => 'venta']],
            ['op2', 'definePrintTemplate', [
                'entity' => 'Venta',
                'name' => 'Comprobante',
                'header' => '<h2>{{ registro.name|upper }}</h2>',
                'body' => '<p>{{ registro.detail }}</p>',
                'footer' => 'Página <span class="xp-page-number"></span> de <span class="xp-page-count"></span>',
                'paperSize' => 'Letter',
                'orientation' => 'landscape',
                'fileName' => 'venta-{{ registro.name|alnum }}',
            ]],
        ])));

        self::assertNull($run->failure()?->message);
        self::assertTrue($run->isFinished());

        $templates = self::getContainer()->get('test.xplaya.print_template_administrator')->all();
        self::assertCount(1, $templates);
        self::assertSame('Comprobante', $templates[0]->name);
        self::assertSame('Venta', $templates[0]->entityName);
        self::assertSame('Letter', $templates[0]->paperSize);
        self::assertSame('landscape', $templates[0]->orientation);
        self::assertSame('venta-{{ registro.name|alnum }}', $templates[0]->fileNamePattern);
        self::assertTrue($templates[0]->isActive);
    }

    public function test_a_plan_can_create_a_report_a_dashboard_and_place_the_report_inside_a_record(): void
    {
        $run = $this->runToEnd(new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Cliente', 'table' => 'cliente']],
            ['op2', 'createEntity', ['name' => 'Venta', 'table' => 'venta']],
            ['op3', 'addField', ['entity' => 'Venta', 'name' => 'monto', 'column' => 'monto', 'type' => 'decimal']],
            ['op4', 'createRelation', ['manyEntity' => 'Venta', 'oneEntity' => 'Cliente', 'belongsToName' => 'cliente', 'hasManyName' => 'ventas', 'fkColumn' => 'cliente_id']],
            ['op5', 'defineReport', [
                'entity' => 'Venta',
                'name' => 'Ventas por mes',
                'chart' => 'bar',
                'measures' => [['alias' => 'total', 'function' => 'sum', 'field' => 'monto']],
                'groupBy' => 'createdAt',
                'groupGranularity' => 'month',
                'levels' => [['field' => 'name']],
            ]],
            ['op6', 'defineDashboard', ['name' => 'Comercial', 'roles' => ['Administrator'], 'panels' => [['report' => 'Ventas por mes', 'width' => 6, 'drillDown' => true]]]],
            ['op7', 'placeReport', ['report' => 'Ventas por mes', 'entity' => 'Cliente', 'destination' => 'rightOfDetail']],
        ])));

        self::assertNull($run->failure()?->message);
        self::assertTrue($run->isFinished());

        $container = self::getContainer();
        $reports = $container->get('test.xplaya.report_administrator')->all();
        self::assertCount(1, $reports);
        self::assertSame('Venta', $reports[0]->entityName);
        self::assertCount(1, $reports[0]->definition->levels);

        $dashboards = $container->get('test.xplaya.dashboard_administrator');
        $all = $dashboards->all();
        self::assertCount(1, $all);
        $panels = $dashboards->panels($all[0]->id);
        self::assertCount(1, $panels);
        self::assertSame($reports[0]->id, $panels[0]->config['reportId']);
        self::assertTrue($panels[0]->config['drillDown']);

        self::assertCount(1, $container->get('test.xplaya.report_placement_administrator')->forEntity('Cliente', 'rightOfDetail'));
    }

    public function test_a_dashboard_for_a_role_that_does_not_exist_fails_and_creates_nothing(): void
    {
        $run = $this->runToEnd(new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Venta', 'table' => 'venta']],
            ['op2', 'defineReport', ['entity' => 'Venta', 'name' => 'Cuántas', 'chart' => 'kpi', 'measures' => [['alias' => 'n', 'function' => 'count']]]],
            ['op3', 'defineDashboard', ['name' => 'Comercial', 'roles' => ['Fantasma'], 'panels' => [['report' => 'Cuántas', 'width' => 6]]]],
        ])));

        self::assertSame('op3', $run->failure()?->operationId);
        self::assertStringContainsString('Fantasma', (string) $run->failure()?->message);
        self::assertCount(0, self::getContainer()->get('test.xplaya.dashboard_administrator')->all());
    }

    public function test_a_print_template_the_sandbox_refuses_fails_its_operation_and_saves_nothing(): void
    {
        $run = $this->runToEnd(new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Venta', 'table' => 'venta']],
            ['op2', 'definePrintTemplate', ['entity' => 'Venta', 'name' => 'Mala', 'body' => '{% include "x" %}']],
        ])));

        self::assertSame('op2', $run->failure()?->operationId);
        self::assertCount(0, self::getContainer()->get('test.xplaya.print_template_administrator')->all());
    }

    public function test_failing_operation_stops_and_keeps_what_was_applied(): void
    {
        $ops = $this->butcherShopOps();
        // op3 usa un campo que no existe: la revalidación la frena antes de tocar nada.
        $ops[2] = ['op3', 'addEnumValue', ['entity' => 'Producto', 'field' => 'noExiste', 'value' => 'res', 'label' => 'Res']];

        $run = $this->runToEnd(new PlanRun($this->plan($ops)));

        self::assertFalse($run->isFinished());
        self::assertSame('hecha', $run->statusOf('op1'));
        self::assertSame('hecha', $run->statusOf('op2'));
        self::assertSame('fallida', $run->statusOf('op3'));
        self::assertSame('pendiente', $run->statusOf('op4'));
        self::assertSame('pendiente', $run->statusOf('op12'));
        self::assertStringContainsString('noExiste', (string) $run->failure()?->message);

        // Lo anterior sigue aplicado; lo posterior no se tocó.
        self::assertTrue($this->entities->has('Producto'));
        self::assertNotNull($this->entities->get('Producto')->fieldByLogicalName('categoria'));
        self::assertFalse($this->entities->has('Proveedor'));

        // Reintentar sin cambios no avanza ni rompe nada.
        $again = $this->executor->step($run);
        self::assertSame('fallida', $again->statusOf('op3'));
        self::assertSame(2, $again->doneCount());
    }

    public function test_resume_after_editing_the_failed_operation(): void
    {
        $ops = $this->butcherShopOps();
        $ops[2] = ['op3', 'addEnumValue', ['entity' => 'Producto', 'field' => 'noExiste', 'value' => 'res', 'label' => 'Res']];
        $failed = $this->runToEnd(new PlanRun($this->plan($ops)));
        self::assertSame('op3', $failed->next()?->id);

        $resumed = $failed->withEditedPlan($this->plan($this->butcherShopOps()));
        $run = $this->runToEnd($resumed);

        self::assertTrue($run->isFinished(), json_encode(self::statuses($run), JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame(12, $run->doneCount());
        self::assertTrue($this->entities->has('Proveedor'));
    }

    public function test_revalidation_rejects_a_plan_that_no_longer_fits_the_real_schema(): void
    {
        // El plan se escribió asumiendo que "Producto" no existía, pero ya existe.
        $run = $this->runToEnd(new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
        ])));
        self::assertTrue($run->isFinished());

        $second = $this->executor->step(new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'otra_tabla']],
        ])));

        self::assertSame('fallida', $second->statusOf('op1'));
        self::assertStringContainsString('V7', (string) $second->failure()?->message);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_entity_definition WHERE name = 'Producto'"));
    }

    public function test_finished_plan_is_returned_unchanged(): void
    {
        $run = $this->runToEnd(new PlanRun($this->plan([
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
        ])));

        self::assertSame($run, $this->executor->step($run));
        self::assertSame(OperationResult::DONE, $run->statusOf('op1'));
    }

    public function test_entities_are_placed_under_the_plan_module_in_the_menu(): void
    {
        $plan = (new SetupPlanParser())->parse(json_encode([
            'version' => 1,
            'resumen' => 'plan de prueba',
            'modulo' => ['nombre' => 'Carnicería', 'icono' => 'package'],
            'operaciones' => [
                ['id' => 'op1', 'op' => 'createEntity', 'motivo' => 'x', 'args' => ['name' => 'Producto', 'table' => 'producto']],
                ['id' => 'op2', 'op' => 'createEntity', 'motivo' => 'x', 'args' => ['name' => 'Proveedor', 'table' => 'proveedor']],
                ['id' => 'op3', 'op' => 'addEntityToModule', 'motivo' => 'x', 'args' => ['entity' => 'Producto']],
                ['id' => 'op4', 'op' => 'addEntityToModule', 'motivo' => 'x', 'args' => ['entity' => 'Proveedor']],
            ],
            'supuestos' => [],
            'noSoportado' => [],
        ], JSON_THROW_ON_ERROR))->plan;
        self::assertNotNull($plan);

        $run = $this->runToEnd(new PlanRun($plan));

        self::assertTrue($run->isFinished(), json_encode(self::statuses($run), JSON_UNESCAPED_UNICODE) ?: '');

        $groups = $this->connection->fetchAllAssociative("SELECT id, requires_admin, icon FROM xplaya_menu_item WHERE kind = 'group' AND label_default = 'Carnicería' AND deleted = 0");
        self::assertCount(1, $groups, 'un solo grupo, aunque dos entidades se agreguen');
        self::assertSame('0', (string) $groups[0]['requires_admin'], 'el módulo es visible para todos los roles');
        self::assertSame('package', $groups[0]['icon']);

        foreach (['Producto', 'Proveedor'] as $entity) {
            $parent = $this->connection->fetchOne('SELECT parent_id FROM xplaya_menu_item WHERE entity_type = ? AND deleted = 0', [$entity]);
            self::assertSame($groups[0]['id'], $parent, "{$entity} debe quedar dentro del módulo");
        }
    }
}
