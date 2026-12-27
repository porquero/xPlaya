<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Dashboard\ChartType;
use Xplaya\Core\Access\Dashboard\DashboardLayout;
use Xplaya\Core\Access\Dashboard\DashboardPanel;
use Xplaya\Core\Access\Dashboard\InvalidReportingConfigException;
use Xplaya\Core\Access\Dashboard\PanelKindRegistry;
use Xplaya\Core\Access\Dashboard\PanelRequest;
use Xplaya\Core\Access\Dashboard\ReportDefinition;
use Xplaya\Core\Access\Dashboard\ReportLevel;
use Xplaya\Core\Access\Dashboard\ReportPanelKind;
use Xplaya\Core\Access\Dashboard\ReportRunner;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\Query\AggregateMeasure;
use Xplaya\Core\Access\Query\DateGranularity;
use Xplaya\Core\Access\Query\MeasureFunction;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\DashboardAdministrator;
use Xplaya\Core\Access\Dashboard\ReportPlacement;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\ReportAdministrator;
use Xplaya\Core\Admin\SchemaSynchronizer;
use Xplaya\Core\Http\ReportStrips;
use Xplaya\Core\Admin\ReportPlacementAdministrator;
use Xplaya\Core\Http\Controller\DashboardController;
use Xplaya\Core\Http\ReportResultPresenter;
use Xplaya\Core\Security\Human\XplayaUser;

/**
 * Reports, dashboards and panels end to end against a real database: what is
 * saved, what is refused and why, and that a panel resolves its report for
 * the person looking at it. Reports run over the seeded Account entity.
 */
final class ReportingConfigTest extends KernelTestCase
{
    private Connection $connection;
    private ReportAdministrator $reports;
    private DashboardAdministrator $dashboards;
    private ReportPlacementAdministrator $placements;
    private ReportStrips $strips;
    private SchemaSynchronizer $schema;
    private EntityMetaProviderInterface $entityMetas;
    private ReportRunner $runner;
    private ReportResultPresenter $presenter;
    private PanelKindRegistry $kinds;
    private UserContext $camila;
    private UserContext $matias;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->reports = $container->get('test.xplaya.report_administrator');
        $this->dashboards = $container->get('test.xplaya.dashboard_administrator');
        $this->placements = $container->get('test.xplaya.report_placement_administrator');
        $this->strips = $container->get('test.xplaya.report_strips');
        $this->schema = $container->get('test.xplaya.schema_synchronizer');
        $this->entityMetas = $container->get('test.xplaya.entity_meta_provider');
        $this->runner = $container->get('test.xplaya.report_runner');
        $this->kinds = $container->get('test.xplaya.panel_kind_registry');
        $this->presenter = $container->get('test.xplaya.report_result_presenter');

        $this->reloadFixtures();
        // The sample reports the system ships are not part of these scenarios.
        $this->connection->executeStatement('DELETE FROM xplaya_report_placement');
        $this->connection->executeStatement('DELETE FROM xplaya_report');

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $this->matias = new UserContext('user-matias', ['role-sales-rep'], ['team-sales'], UserType::Regular);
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
    }

    private function byIndustry(): ReportDefinition
    {
        return new ReportDefinition(
            ChartType::Bar,
            [new AggregateMeasure('n', MeasureFunction::Count)],
            groupBy: 'industry',
        );
    }

    /** @return list<string> */
    private function issuesOf(callable $save): array
    {
        try {
            $save();
        } catch (InvalidReportingConfigException $e) {
            return $e->issues;
        }

        self::fail('Expected the configuration to be refused.');
    }

    public function test_a_report_is_saved_and_read_back_with_its_whole_definition(): void
    {
        $definition = new ReportDefinition(
            ChartType::Line,
            [
                new AggregateMeasure('total', MeasureFunction::Sum, 'creditLimit'),
                new AggregateMeasure('retail', MeasureFunction::Ratio, filters: ['industry' => ['Retail', 'Banca']], denominatorFilters: ['name' => 'x']),
            ],
            groupBy: 'createdAt',
            groupGranularity: DateGranularity::Month,
            seriesBy: 'industry',
            filters: ['industry' => 'Retail'],
            periodField: 'createdAt',
            limit: 20,
            format: 'currency',
        );

        $id = $this->reports->create('  Ventas por mes ', 'Account', $definition);
        $found = $this->reports->find($id);

        self::assertSame('Ventas por mes', $found->name);
        self::assertSame('Account', $found->entityName);
        self::assertEquals($definition, $found->definition);
        self::assertCount(1, $this->reports->all());
    }

    public function test_a_report_runs_for_the_person_looking_at_it(): void
    {
        $id = $this->reports->create('Cuentas por rubro', 'Account', $this->byIndustry());
        $report = $this->reports->find($id);

        $result = $this->runner->run($report, $this->camila);

        self::assertSame('bar', $result['chart']);
        self::assertSame(['n'], $result['measures']);
        self::assertSame(2.0, $result['totals']['n']);
        self::assertSame(['Construction', 'Retail'], array_column($result['groups'], 'group'), 'ties keep the group order');
    }

    public function test_a_list_report_returns_records_the_viewer_can_read(): void
    {
        $id = $this->reports->create('Cuentas', 'Account', new ReportDefinition(ChartType::List, filters: ['industry' => 'Retail'], limit: 10));

        $result = $this->runner->run($this->reports->find($id), $this->camila);

        self::assertSame('list', $result['chart']);
        self::assertSame(1, $result['total']);
        self::assertSame('Ferreteria El Pilar Ltda.', $result['rows'][0]['name']);
        self::assertContains('name', $result['columns']);
    }

    public function test_a_list_report_shows_only_the_chosen_columns_in_that_order(): void
    {
        $id = $this->reports->create('Cuentas', 'Account', new ReportDefinition(ChartType::List, filters: ['industry' => 'Retail'], limit: 10, columns: ['industry', 'name']));

        $report = $this->reports->find($id);
        $result = $this->runner->run($report, $this->camila);

        self::assertSame(['industry', 'name'], $result['columns']);
        self::assertSame(['industry', 'name'], $report->definition->columns);
        self::assertSame('detail', $result['recordLink']);
        self::assertNotEmpty($result['rows'][0]['id']);

        $this->expectException(InvalidReportingConfigException::class);
        $this->reports->create('Otra', 'Account', new ReportDefinition(ChartType::List, limit: 10, columns: ['noExiste']));
    }

    public function test_a_report_is_refused_when_it_cannot_work(): void
    {
        $measure = [new AggregateMeasure('n', MeasureFunction::Count)];

        $cases = [
            'sin medidas' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Bar, [], groupBy: 'industry')), 'Medidas'],
            'barras sin grupo' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Bar, $measure)), 'Agrupar por'],
            'contador agrupado' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Kpi, $measure, groupBy: 'industry')), 'contador'],
            'suma sobre texto' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Kpi, [new AggregateMeasure('s', MeasureFunction::Sum, 'name')])), 'numérico'],
            'suma sin campo' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Kpi, [new AggregateMeasure('s', MeasureFunction::Sum)])), 'numérico'],
            'fecha sin granularidad' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Bar, $measure, groupBy: 'createdAt')), 'fecha'],
            'granularidad sin fecha' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Bar, $measure, groupBy: 'industry', groupGranularity: DateGranularity::Month)), 'granularidad'],
            'apiladas sin serie' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::StackedBar, $measure, groupBy: 'industry')), 'apiladas'],
            'torta con dos medidas' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Pie, [...$measure, new AggregateMeasure('m', MeasureFunction::Count)], groupBy: 'industry')), 'torta'],
            'campo que no existe' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Bar, $measure, groupBy: 'noExiste')), 'noExiste'],
            'filtro por campo que no existe' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Kpi, $measure, filters: ['noExiste' => 1])), 'noExiste'],
            'periodo sobre un campo que no es fecha' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Kpi, $measure, periodField: 'name')), 'fecha'],
            'nombre de medida invalido' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Kpi, [new AggregateMeasure('1 mal', MeasureFunction::Count)])), 'nombre'],
            'medida repetida' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Bar, [...$measure, ...$measure], groupBy: 'industry')), 'repetido'],
            'tope fuera de rango' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Bar, $measure, groupBy: 'industry', limit: 500)), 'grupos'],
            'listado con medidas' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::List, $measure)), 'listado'],
            'formato desconocido' => [fn () => $this->reports->create('A', 'Account', new ReportDefinition(ChartType::Kpi, $measure, format: 'euros')), 'Formato'],
            'entidad que no existe' => [fn () => $this->reports->create('A', 'Nada', new ReportDefinition(ChartType::Kpi, $measure)), 'Entidad'],
            'sin nombre' => [fn () => $this->reports->create('  ', 'Account', new ReportDefinition(ChartType::Kpi, $measure)), 'Nombre'],
        ];

        foreach ($cases as $label => [$save, $mention]) {
            $issues = $this->issuesOf($save);
            self::assertStringContainsString($mention, implode(' ', $issues), "case: {$label}");
        }

        self::assertSame([], $this->reports->all(), 'nothing is saved when a report is refused');
    }

    public function test_every_problem_of_a_report_is_listed_at_once(): void
    {
        $issues = $this->issuesOf(fn () => $this->reports->create('', 'Account', new ReportDefinition(ChartType::Bar, [], format: 'euros')));

        self::assertGreaterThanOrEqual(3, count($issues));
    }

    public function test_two_reports_cannot_share_a_name_but_a_report_can_keep_its_own(): void
    {
        $id = $this->reports->create('Cuentas', 'Account', $this->byIndustry());

        $issues = $this->issuesOf(fn () => $this->reports->create('cuentas', 'Account', $this->byIndustry()));
        self::assertStringContainsString('ya hay otro informe', implode(' ', $issues));

        $this->reports->update($id, 'Cuentas', $this->byIndustry());
        $this->reports->update($id, 'Cuentas por rubro', $this->byIndustry());
        self::assertSame('Cuentas por rubro', $this->reports->find($id)->name);
        self::assertSame('Account', $this->reports->find($id)->entityName, 'the entity never changes');
    }

    public function test_deleting_a_report_hides_it(): void
    {
        $id = $this->reports->create('Cuentas', 'Account', $this->byIndustry());
        $this->reports->delete($id);

        self::assertSame([], $this->reports->all());
        $this->expectException(\LogicException::class);
        $this->reports->find($id);
    }

    public function test_a_dashboard_keeps_its_roles_and_replaces_them_on_save(): void
    {
        $id = $this->dashboards->create(' Comercial ', ['role-sales-rep', 'role-sales-rep', ' ', 'role-finance']);

        self::assertSame('Comercial', $this->dashboards->find($id)->name);
        self::assertSame(['role-finance', 'role-sales-rep'], $this->dashboards->find($id)->roleIds);

        $this->dashboards->update($id, 'Comercial', ['role-acct-mgr']);
        self::assertSame(['role-acct-mgr'], $this->dashboards->find($id)->roleIds);

        // A role taken off and put back again must not collide with its old row.
        $this->dashboards->update($id, 'Comercial', ['role-acct-mgr', 'role-finance']);
        self::assertSame(['role-acct-mgr', 'role-finance'], $this->dashboards->find($id)->roleIds);
    }

    public function test_dashboards_are_ordered_by_creation_and_refuse_a_repeated_name_or_an_unknown_role(): void
    {
        $first = $this->dashboards->create('Comercial', []);
        $second = $this->dashboards->create('Financiero', []);

        self::assertSame([$first, $second], array_map(static fn ($d) => $d->id, $this->dashboards->all()));

        $issues = $this->issuesOf(fn () => $this->dashboards->create('comercial', []));
        self::assertStringContainsString('ya hay otro tablero', implode(' ', $issues));

        $issues = $this->issuesOf(fn () => $this->dashboards->create('Operativo', ['role-que-no-existe']));
        self::assertStringContainsString('role-que-no-existe', implode(' ', $issues));
    }

    public function test_a_panel_is_checked_by_its_own_kind(): void
    {
        $dashboard = $this->dashboards->create('Comercial', []);
        $reportId = $this->reports->create('Cuentas', 'Account', $this->byIndustry());

        self::assertTrue($this->kinds->has(ReportPanelKind::KIND));

        $panelId = $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId, 'drillDown' => true], 6);
        $panel = $this->dashboards->findPanel($panelId);
        self::assertSame(['reportId' => $reportId, 'drillDown' => true], $panel->config);
        self::assertSame(6, $panel->width);

        $bad = [
            'tipo desconocido' => [fn () => $this->dashboards->addPanel($dashboard, 'cohete', [], 6), 'cohete'],
            'sin informe' => [fn () => $this->dashboards->addPanel($dashboard, 'report', [], 6), 'Informe'],
            'informe que no existe' => [fn () => $this->dashboards->addPanel($dashboard, 'report', ['reportId' => 'nada'], 6), 'ya no existe'],
            'ancho de cero' => [fn () => $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId], 0), 'Ancho'],
            'ancho de trece' => [fn () => $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId], 13), 'Ancho'],
        ];
        foreach ($bad as $label => [$save, $mention]) {
            self::assertStringContainsString($mention, implode(' ', $this->issuesOf($save)), "case: {$label}");
        }

        self::assertCount(1, $this->dashboards->panels($dashboard));
    }

    public function test_the_layout_of_a_dashboard_is_saved_and_decides_the_order(): void
    {
        $dashboard = $this->dashboards->create('Comercial', []);
        $reportId = $this->reports->create('Cuentas', 'Account', $this->byIndustry());
        $a = $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId], 6, 3);
        $b = $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId], 6);
        self::assertSame(3, $this->dashboards->findPanel($a)->height);
        self::assertSame(DashboardPanel::DEFAULT_HEIGHT, $this->dashboards->findPanel($b)->height);
        self::assertNull($this->dashboards->findPanel($a)->x, 'a panel nobody placed has no position yet');

        $this->dashboards->saveLayout($dashboard, [
            ['id' => $a, 'x' => 0, 'y' => 4, 'w' => 12, 'h' => 5],
            ['id' => $b, 'x' => 3, 'y' => 0, 'w' => 6, 'h' => 4],
        ]);

        $saved = $this->dashboards->findPanel($a);
        self::assertSame([0, 4, 12, 5], [$saved->x, $saved->y, $saved->width, $saved->height]);
        self::assertSame([$b, $a], array_map(static fn ($p) => $p->id, $this->dashboards->panels($dashboard)), 'top to bottom');
    }

    public function test_the_layout_also_sets_whether_a_report_panel_allows_drill_down(): void
    {
        $dashboard = $this->dashboards->create('Comercial', []);
        $reportId = $this->reports->create('Cuentas', 'Account', $this->byIndustry());
        $a = $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId], 6);

        $this->dashboards->saveLayout($dashboard, [['id' => $a, 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4, 'drillDown' => true]]);
        self::assertTrue($this->dashboards->findPanel($a)->config['drillDown']);
        self::assertSame($reportId, $this->dashboards->findPanel($a)->config['reportId']);

        $this->dashboards->saveLayout($dashboard, [['id' => $a, 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4]]);
        self::assertTrue($this->dashboards->findPanel($a)->config['drillDown'], 'a layout that says nothing leaves it as it was');

        $this->dashboards->saveLayout($dashboard, [['id' => $a, 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4, 'drillDown' => false]]);
        self::assertFalse($this->dashboards->findPanel($a)->config['drillDown']);
    }

    private function contactsOfAnAccount(): ReportDefinition
    {
        return new ReportDefinition(ChartType::Kpi, [new AggregateMeasure('n', MeasureFunction::Count)]);
    }

    public function test_a_report_tied_to_a_record_counts_only_what_belongs_to_it(): void
    {
        $id = $this->reports->create('Contactos de la cuenta', 'Contact', $this->contactsOfAnAccount());
        $report = $this->reports->find($id);
        self::assertSame('accountId', $this->reports->contextFieldFor($report, 'Account'), 'the context comes from the relation');
        self::assertSame(['Account'], $this->reports->contextEntities($report));

        $all = $this->runner->run($report, $this->camila);
        $mine = $this->runner->run($report, $this->camila, null, null, 'accountId', 'acct-andes-sur');

        self::assertSame(1, (int) $mine['totals']['n']);
        self::assertGreaterThan((int) $mine['totals']['n'], (int) $all['totals']['n'], 'without a record it counts everything');
    }

    public function test_a_report_is_placed_above_the_detail_of_the_entity_its_context_points_to(): void
    {
        $tied = $this->reports->create('Contactos de la cuenta', 'Contact', $this->contactsOfAnAccount());
        $free = $this->reports->create('Cuentas por rubro', 'Account', $this->byIndustry());

        $placement = $this->placements->add($tied, ReportPlacement::ABOVE_DETAIL, 'Account');
        $side = $this->placements->add($tied, ReportPlacement::RIGHT_OF_DETAIL, 'Account');
        self::assertSame([$side], array_map(static fn ($p) => $p->id, $this->placements->forEntity('Account', ReportPlacement::RIGHT_OF_DETAIL)));
        $this->placements->add($free, ReportPlacement::ABOVE_LIST, 'Account');

        self::assertSame([$placement], array_map(static fn ($p) => $p->id, $this->placements->forEntity('Account', ReportPlacement::ABOVE_DETAIL)));
        self::assertCount(1, $this->placements->forEntity('Account', ReportPlacement::ABOVE_LIST));
        self::assertCount(2, $this->placements->forReport($tied));

        $this->placements->delete($placement);
        self::assertSame([], $this->placements->forEntity('Account', ReportPlacement::ABOVE_DETAIL));
    }

    public function test_a_report_cell_in_the_detail_layout_is_kept_and_resolved_for_the_record(): void
    {
        $tied = $this->reports->create('Contactos de la cuenta', 'Contact', $this->contactsOfAnAccount());
        $free = $this->reports->create('Cuentas por rubro', 'Account', $this->byIndustry());

        $this->schema->setDetailLayout('Account', [
            ['cells' => [['type' => 'field', 'name' => 'name', 'width' => 6], ['type' => 'report', 'name' => $tied, 'width' => 6]]],
            ['cells' => [['type' => 'report', 'name' => $free, 'width' => 12]]],
        ]);

        $meta = $this->entityMetas->get('Account');
        $cell = $meta->detailLayout->rows[0]->cells[1];
        self::assertTrue($cell->isReport());
        self::assertSame($tied, $cell->name);

        $cells = $this->strips->cells($meta, 'acct-andes-sur');
        self::assertSame([$tied], array_keys($cells), 'only the report tied to this entity is drawn');
        self::assertSame('Contactos de la cuenta', $cells[$tied]['name']);
        self::assertStringContainsString('/entities/Account/acct-andes-sur/report-cells/' . $tied . '/data', $cells[$tied]['url']);
    }

    public function test_a_report_cell_must_name_a_report_and_only_once(): void
    {
        $tied = $this->reports->create('Contactos de la cuenta', 'Contact', $this->contactsOfAnAccount());

        foreach ([
            'sin id' => [[['cells' => [['type' => 'report', 'name' => '', 'width' => 6]]]], 'necesita el id'],
            'repetido' => [[['cells' => [['type' => 'report', 'name' => $tied, 'width' => 6], ['type' => 'report', 'name' => $tied, 'width' => 6]]]], 'más de una vez'],
        ] as $label => [$rows, $mention]) {
            try {
                $this->schema->setDetailLayout('Account', $rows);
                self::fail($label . ': debia rechazarse');
            } catch (\LogicException $e) {
                self::assertStringContainsString($mention, $e->getMessage(), $label);
            }
        }
    }

    public function test_a_placement_that_cannot_work_is_refused(): void
    {
        $tied = $this->reports->create('Contactos de la cuenta', 'Contact', $this->contactsOfAnAccount());
        $free = $this->reports->create('Cuentas por rubro', 'Account', $this->byIndustry());

        $cases = [
            'sobre un detalle sin relación' => [fn () => $this->placements->add($free, ReportPlacement::ABOVE_DETAIL, 'Account'), 'no se relaciona'],
            'a la derecha sin relación' => [fn () => $this->placements->add($free, ReportPlacement::RIGHT_OF_DETAIL, 'Account'), 'no se relaciona'],
            'relación con otra entidad' => [fn () => $this->placements->add($tied, ReportPlacement::ABOVE_DETAIL, 'Task'), 'no se relaciona'],
            'lugar desconocido' => [fn () => $this->placements->add($free, 'abajo', 'Account'), 'Lugar'],
            'entidad inexistente' => [fn () => $this->placements->add($free, ReportPlacement::ABOVE_LIST, 'Nada'), 'no existe'],
        ];
        foreach ($cases as $label => [$add, $mention]) {
            self::assertStringContainsStringIgnoringCase($mention, implode(' ', $this->issuesOf($add)), "case: {$label}");
        }

        $this->placements->add($free, ReportPlacement::ABOVE_LIST, 'Account');
        self::assertStringContainsString('ya se muestra', implode(' ', $this->issuesOf(fn () => $this->placements->add($free, ReportPlacement::ABOVE_LIST, 'Account'))));
    }

    private function withLevels(): ReportDefinition
    {
        return new ReportDefinition(
            ChartType::Bar,
            [new AggregateMeasure('n', MeasureFunction::Count)],
            groupBy: 'industry',
            levels: [new ReportLevel('createdAt', DateGranularity::Year), new ReportLevel('name')],
        );
    }

    public function test_the_levels_of_a_breakdown_are_saved_and_checked(): void
    {
        $id = $this->reports->create('Por rubro y año', 'Account', $this->withLevels());
        $levels = $this->reports->find($id)->definition->levels;
        self::assertSame(['createdAt', 'name'], array_map(static fn (ReportLevel $l): string => $l->field, $levels));
        self::assertSame(DateGranularity::Year, $levels[0]->granularity);

        $measure = [new AggregateMeasure('n', MeasureFunction::Count)];
        $cases = [
            'sin agrupación' => [new ReportDefinition(ChartType::Kpi, $measure, levels: [new ReportLevel('name')]), 'agrupar'],
            'fecha sin granularidad' => [new ReportDefinition(ChartType::Bar, $measure, groupBy: 'industry', levels: [new ReportLevel('createdAt')]), 'fecha'],
            'campo repetido' => [new ReportDefinition(ChartType::Bar, $measure, groupBy: 'industry', levels: [new ReportLevel('industry')]), 'otro nivel'],
            'campo inexistente' => [new ReportDefinition(ChartType::Bar, $measure, groupBy: 'industry', levels: [new ReportLevel('noExiste')]), 'noExiste'],
            'demasiados' => [new ReportDefinition(ChartType::Bar, $measure, groupBy: 'industry', levels: [new ReportLevel('name'), new ReportLevel('title'), new ReportLevel('website'), new ReportLevel('description')]), 'máximo'],
        ];
        foreach ($cases as $label => [$definition, $mention]) {
            self::assertStringContainsStringIgnoringCase($mention, implode(' ', $this->issuesOf(fn () => $this->reports->create('A', 'Account', $definition))), "case: {$label}");
        }
    }

    public function test_going_down_a_level_counts_only_inside_the_chosen_group(): void
    {
        $report = $this->reports->find($this->reports->create('Por rubro y año', 'Account', $this->withLevels()));

        $top = $this->runner->run($report, $this->camila);
        self::assertSame('industry', $top['groupField']);
        self::assertSame(0, $top['level']);
        self::assertSame(3, $top['levels']);

        $first = null;
        foreach ($top['groups'] as $group) {
            if (!$group['isOthers'] && $group['group'] !== '') {
                $first = $group;
                break;
            }
        }
        self::assertNotNull($first);

        $inside = $this->runner->run($report, $this->camila, null, null, null, null, [(string) $first['group']]);
        self::assertSame('createdAt', $inside['groupField']);
        self::assertSame(1, $inside['level']);
        self::assertSame($first['values']['n'], array_sum(array_map(static fn (array $g): float|int => $g['values']['n'], $inside['groups'])), 'the lower level adds up to the group clicked');

        $year = (string) $inside['groups'][0]['group'];
        $deepest = $this->runner->run($report, $this->camila, null, null, null, null, [(string) $first['group'], $year]);
        self::assertSame('name', $deepest['groupField']);
        self::assertSame($inside['groups'][0]['values']['n'], array_sum(array_map(static fn (array $g): float|int => $g['values']['n'], $deepest['groups'])));

        $this->expectException(\InvalidArgumentException::class);
        $this->runner->run($report, $this->camila, null, null, null, null, [(string) $first['group'], $year, 'x', 'y']);
    }

    public function test_after_the_last_level_the_records_behind_the_group_are_listed(): void
    {
        $report = $this->reports->find($this->reports->create('Por rubro y año', 'Account', $this->withLevels()));
        $top = $this->runner->run($report, $this->camila);
        $industry = null;
        foreach ($top['groups'] as $group) {
            if (!$group['isOthers'] && $group['group'] !== '') {
                $industry = $group;
                break;
            }
        }
        self::assertNotNull($industry);
        $year = (string) $this->runner->run($report, $this->camila, null, null, null, null, [(string) $industry['group']])['groups'][0]['group'];
        $names = $this->runner->run($report, $this->camila, null, null, null, null, [(string) $industry['group'], $year]);
        $name = (string) $names['groups'][0]['group'];

        $records = $this->runner->run($report, $this->camila, null, null, null, null, [(string) $industry['group'], $year, $name]);

        self::assertSame('list', $records['chart']);
        self::assertTrue($records['records']);
        self::assertSame(3, $records['level']);
        self::assertSame((int) $names['groups'][0]['values']['n'], $records['total'], 'the records are the ones the last number counted');
        foreach ($records['rows'] as $row) {
            self::assertSame($name, $row['name']);
            self::assertSame((string) $industry['group'], (string) $row['industry']);
        }
    }

    public function test_a_report_grouped_once_lists_its_records_when_a_group_is_chosen(): void
    {
        $report = $this->reports->find($this->reports->create('Cuentas por rubro', 'Account', $this->byIndustry()));
        $top = $this->runner->run($report, $this->camila);
        $group = $top['groups'][0];

        $records = $this->runner->run($report, $this->camila, null, null, null, null, [(string) $group['group']]);

        self::assertSame('list', $records['chart']);
        self::assertSame((int) $group['values'][array_key_first($group['values'])], $records['total']);
    }

    public function test_a_panel_goes_down_a_level_only_when_it_allows_the_breakdown(): void
    {
        $reportId = $this->reports->create('Por rubro y año', 'Account', $this->withLevels());
        $kind = $this->kinds->get(ReportPanelKind::KIND);
        $industry = (string) $this->runner->run($this->reports->find($reportId), $this->camila)['groups'][0]['group'];

        $allowed = $kind->resolve(['reportId' => $reportId, 'drillDown' => true], $this->camila, new PanelRequest(path: [$industry]));
        self::assertTrue($allowed['drillDown']);
        self::assertSame('createdAt', $allowed['result']['groupField']);

        $refused = $kind->resolve(['reportId' => $reportId, 'drillDown' => false], $this->camila, new PanelRequest(path: [$industry]));
        self::assertFalse($refused['drillDown']);
        self::assertSame('industry', $refused['result']['groupField'], 'without the permission the path is ignored');
    }

    public function test_a_layout_that_does_not_fit_the_grid_is_refused_as_a_whole(): void
    {
        $dashboard = $this->dashboards->create('Comercial', []);
        $other = $this->dashboards->create('Otro', []);
        $reportId = $this->reports->create('Cuentas', 'Account', $this->byIndustry());
        $a = $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId], 6);
        $foreign = $this->dashboards->addPanel($other, 'report', ['reportId' => $reportId], 6);

        $cases = [
            'se sale por la derecha' => [['id' => $a, 'x' => 8, 'y' => 0, 'w' => 6, 'h' => 4], 'columnas'],
            'alto de cero' => [['id' => $a, 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 0], 'alto'],
            'alto de trece' => [['id' => $a, 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 13], 'alto'],
            'panel de otro tablero' => [['id' => $foreign, 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4], 'no es de este tablero'],
        ];
        foreach ($cases as $name => [$cell, $message]) {
            try {
                $this->dashboards->saveLayout($dashboard, [$cell]);
                self::fail($name . ': debia rechazarse');
            } catch (InvalidReportingConfigException $e) {
                self::assertStringContainsString($message, implode(' ', $e->issues), $name);
            }
        }
        self::assertNull($this->dashboards->findPanel($a)->x, 'nothing was written');
        self::assertNull($this->dashboards->findPanel($foreign)->x);
    }

    public function test_panels_without_a_position_flow_left_to_right_after_the_placed_ones(): void
    {
        $panel = static fn (string $id, int $w, int $h, ?int $x = null, ?int $y = null): DashboardPanel => new DashboardPanel($id, 'd', 'report', [], 1, $w, $h, $x, $y);
        $resolved = DashboardLayout::resolve([
            $panel('placed', 12, 2, 0, 0),
            $panel('a', 6, 3),
            $panel('b', 6, 4),
            $panel('c', 6, 2),
        ]);

        self::assertSame(
            [['placed', 0, 0], ['a', 0, 2], ['b', 6, 2], ['c', 0, 6]],
            array_map(static fn (array $r): array => [$r['panel']->id, $r['x'], $r['y']], $resolved),
        );
    }

    public function test_panels_keep_an_order_that_can_be_moved(): void
    {
        $dashboard = $this->dashboards->create('Comercial', []);
        $reportId = $this->reports->create('Cuentas', 'Account', $this->byIndustry());
        $a = $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId], 6);
        $b = $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId], 6);
        $c = $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId], 12);

        $order = fn (): array => array_map(static fn ($p) => $p->id, $this->dashboards->panels($dashboard));
        self::assertSame([$a, $b, $c], $order());

        $this->dashboards->movePanel($c, up: true);
        self::assertSame([$a, $c, $b], $order());

        $this->dashboards->movePanel($a, up: true);
        self::assertSame([$a, $c, $b], $order(), 'the first panel cannot go further up');

        $this->dashboards->movePanel($b, up: false);
        self::assertSame([$a, $c, $b], $order(), 'the last panel cannot go further down');

        $this->dashboards->deletePanel($c);
        self::assertSame([$a, $b], $order());

        $this->dashboards->updatePanel($a, ['reportId' => $reportId, 'drillDown' => false], 4);
        self::assertSame(4, $this->dashboards->findPanel($a)->width);
    }

    public function test_deleting_a_dashboard_takes_its_panels_with_it(): void
    {
        $dashboard = $this->dashboards->create('Comercial', ['role-sales-rep']);
        $reportId = $this->reports->create('Cuentas', 'Account', $this->byIndustry());
        $panel = $this->dashboards->addPanel($dashboard, 'report', ['reportId' => $reportId], 6);

        $this->dashboards->delete($dashboard);

        self::assertSame([], $this->dashboards->all());
        self::assertSame([], $this->dashboards->panels($dashboard));
        $this->expectException(\LogicException::class);
        $this->dashboards->findPanel($panel);
    }

    public function test_a_report_panel_resolves_its_report_for_each_viewer(): void
    {
        $reportId = $this->reports->create('Cuentas', 'Account', new ReportDefinition(
            ChartType::Kpi,
            [new AggregateMeasure('n', MeasureFunction::Count)],
        ));
        $kind = $this->kinds->get('report');

        $forCamila = $kind->resolve(['reportId' => $reportId, 'drillDown' => true], $this->camila, new PanelRequest());
        self::assertSame($reportId, $forCamila['reportId']);
        self::assertTrue($forCamila['drillDown']);
        self::assertSame(2.0, $forCamila['result']['totals']['n']);

        // Another team's record is outside matias's scope.
        $this->connection->executeStatement(
            "INSERT INTO xplaya_account (id, name, industry, created_by_id) VALUES ('acct-otro', 'Otra', 'Retail', 'user-camila')",
        );
        $forMatias = $kind->resolve(['reportId' => $reportId], $this->matias, new PanelRequest());
        self::assertSame(2.0, $forMatias['result']['totals']['n']);
        self::assertSame(3.0, $kind->resolve(['reportId' => $reportId], $this->camila, new PanelRequest())['result']['totals']['n']);

        self::assertSame('@XplayaCore/dashboard/_report_widget.html.twig', $kind->template());

        $this->reports->delete($reportId);
        self::assertSame(['missing' => true], $kind->resolve(['reportId' => $reportId], $this->camila, new PanelRequest()));
    }

    public function test_a_report_panel_applies_the_period_it_is_asked_for(): void
    {
        $this->connection->executeStatement("UPDATE xplaya_account SET created_at = '2026-01-15 10:00:00' WHERE id = 'acct-andes-sur'");
        $this->connection->executeStatement("UPDATE xplaya_account SET created_at = '2026-02-15 10:00:00' WHERE id = 'acct-el-pilar'");

        $reportId = $this->reports->create('Cuentas nuevas', 'Account', new ReportDefinition(
            ChartType::Kpi,
            [new AggregateMeasure('n', MeasureFunction::Count)],
            periodField: 'createdAt',
        ));
        $kind = $this->kinds->get('report');

        $january = $kind->resolve(['reportId' => $reportId], $this->camila, new PanelRequest('2026-01-01', '2026-01-31'));
        self::assertSame(1.0, $january['result']['totals']['n']);

        $both = $kind->resolve(['reportId' => $reportId], $this->camila, new PanelRequest());
        self::assertSame(2.0, $both['result']['totals']['n']);
    }

    public function test_the_groups_of_a_chart_carry_the_name_of_the_related_record(): void
    {
        $this->connection->executeStatement("INSERT INTO xplaya_contact (id, first_name, last_name, account_id) VALUES ('c-1', 'Ana', 'Pérez', 'acct-el-pilar'), ('c-2', 'Luis', 'Soto', 'acct-el-pilar')");
        $reportId = $this->reports->create('Contactos por cuenta', 'Contact', new ReportDefinition(
            ChartType::Bar,
            [new AggregateMeasure('n', MeasureFunction::Count)],
            groupBy: 'accountId',
        ));

        $result = $this->presenter->present($this->runner->run($this->reports->find($reportId), $this->camila), $this->camila);

        self::assertSame('acct-el-pilar', $result['groups'][0]['group']);
        self::assertSame('Ferreteria El Pilar Ltda.', $result['groups'][0]['groupLabel']);
    }

    public function test_a_list_carries_the_label_of_each_column(): void
    {
        $reportId = $this->reports->create('Cuentas', 'Account', new ReportDefinition(ChartType::List, limit: 10));

        $result = $this->presenter->present($this->runner->run($this->reports->find($reportId), $this->camila), $this->camila);

        self::assertArrayHasKey('name', $result['columnLabels']);
        self::assertNotSame('', $result['columnLabels']['name']);
        self::assertCount(count($result['rows']), $result['rows']);
    }

    public function test_a_dashboard_is_seen_by_its_roles_and_by_administrators(): void
    {
        $id = $this->dashboards->create('Comercial', ['role-sales-rep']);
        $dashboard = $this->dashboards->find($id);
        $admin = new UserContext('user-admin', [], [], UserType::Regular, isPlatformAdmin: true);

        self::assertTrue($dashboard->isVisibleTo($this->matias));
        self::assertFalse($dashboard->isVisibleTo($this->camila), 'a role that is not assigned does not see it');
        self::assertTrue($dashboard->isVisibleTo($admin));

        $noRoles = $this->dashboards->find($this->dashboards->create('Interno', []));
        self::assertFalse($noRoles->isVisibleTo($this->matias));
        self::assertTrue($noRoles->isVisibleTo($admin));
    }

    private function homeAs(array $roles, string $query = ''): string
    {
        $user = new XplayaUser('user-x', 'X', 'x@example.com', null, $roles, [], false);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        return (string) self::getContainer()->get(DashboardController::class)(Request::create('/' . $query))->getContent();
    }

    public function test_the_home_shows_the_tabs_of_the_viewers_roles_with_their_panels(): void
    {
        $reportId = $this->reports->create('Cuentas', 'Account', new ReportDefinition(ChartType::Kpi, [new AggregateMeasure('n', MeasureFunction::Count)]));
        $comercial = $this->dashboards->create('Comercial', ['role-sales-rep']);
        $this->dashboards->create('Directorio', ['role-admin']);
        $panelId = $this->dashboards->addPanel($comercial, 'report', ['reportId' => $reportId], 6);

        $html = $this->homeAs(['role-sales-rep']);

        self::assertStringContainsString('Comercial', $html);
        self::assertStringNotContainsString('Directorio', $html, 'a dashboard of another role is not offered');
        self::assertStringContainsString('/panels/' . $panelId . '/data', $html);
        self::assertStringContainsString('--w: 6; --h: 4', $html);
        self::assertStringNotContainsString('from=', $html, 'no period limit by default');
    }

    public function test_the_chosen_period_travels_to_every_panel_and_an_unknown_one_is_ignored(): void
    {
        $reportId = $this->reports->create('Cuentas', 'Account', new ReportDefinition(ChartType::Kpi, [new AggregateMeasure('n', MeasureFunction::Count)], periodField: 'createdAt'));
        $comercial = $this->dashboards->create('Comercial', ['role-sales-rep']);
        $this->dashboards->addPanel($comercial, 'report', ['reportId' => $reportId], 12);

        $html = $this->homeAs(['role-sales-rep'], '?periodo=thisYear');
        self::assertMatchesRegularExpression('/from=' . date('Y') . '-01-01/', $html);
        self::assertStringContainsString('value="thisYear" selected', $html);

        self::assertStringNotContainsString('from=', $this->homeAs(['role-sales-rep'], '?periodo=nonsense'));
    }

    public function test_someone_without_a_dashboard_keeps_the_shortcuts(): void
    {
        $this->dashboards->create('Directorio', ['role-admin']);

        $html = $this->homeAs(['role-sales-rep']);

        self::assertStringNotContainsString('Directorio', $html);
        self::assertStringContainsString('Ver listado', $html);
    }
}
