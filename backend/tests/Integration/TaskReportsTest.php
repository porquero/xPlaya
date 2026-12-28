<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\TimeZoneProviderInterface;
use Xplaya\Core\Access\Dashboard\ChartType;
use Xplaya\Core\Access\Dashboard\Report;
use Xplaya\Core\Access\Dashboard\ReportDefinition;
use Xplaya\Core\Access\Dashboard\ReportRunner;
use Xplaya\Core\Access\Query\AggregateMeasure;
use Xplaya\Core\Access\Query\MeasureFunction;
use Xplaya\Core\Security\UserContextFactory;
use Xplaya\Core\Http\Controller\EntityCreatePageController;
use Xplaya\Core\Http\Controller\EntityDetailPageController;
use Xplaya\Core\Http\Controller\ReportPlacementDataController;
use Xplaya\Core\Security\Human\XplayaUser;

/** The reports the system ships over the task list. */
final class TaskReportsTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->connection = $container->get('test.xplaya.connection');

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);
            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            foreach ((new \Xplaya\Core\Access\Migration\SqlStatementSplitter())->split($sql) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }

        $user = new XplayaUser('user-camila', 'Camila', 'camila@example.com', null, ['role-admin'], [], true);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $this->connection->executeStatement('DELETE FROM xplaya_task');
        foreach (['overdue', 'not_started', 'completed', 'completed'] as $i => $status) {
            $this->connection->executeStatement(
                "INSERT INTO xplaya_task (id, name, status, assigned_user_id, created_at, modified_at, deleted) VALUES (?, 'Tarea', ?, 'user-camila', NOW(), NOW(), 0)",
                ['t-rep-' . $i, $status],
            );
        }
    }

    /** @return array<string, mixed> */
    private function data(string $placement): array
    {
        $response = self::getContainer()->get(ReportPlacementDataController::class)($placement, new Request());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['result'];
    }

    public function test_a_new_task_can_be_assigned_and_its_detail_names_the_person(): void
    {
        $request = Request::create('/entities/Task/new', 'GET');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $form = (string) self::getContainer()->get(EntityCreatePageController::class)('Task', $request)->getContent();
        $detail = (string) self::getContainer()->get(EntityDetailPageController::class)('Task', 't-rep-0')->getContent();

        self::assertStringContainsString('name="assignedUserId"', $form);
        self::assertMatchesRegularExpression('#href="/entities/User/user-camila">\s*Camila Soto#', $detail);
    }

    public function test_a_date_condition_covers_the_whole_day_of_a_date_time(): void
    {
        $container = self::getContainer();
        $zone = new \DateTimeZone($container->get(TimeZoneProviderInterface::class)->timeZone());
        $today = new \DateTimeImmutable('now', $zone);
        $data = $container->get(DataAccessInterface::class);
        $camila = $container->get(UserContextFactory::class)->fromToken($container->get(TokenStorageInterface::class)->getToken());
        foreach (['yesterday 23:59', 'today 00:00', 'today 23:59', 'tomorrow 00:00'] as $when) {
            $data->create('Task', ['name' => 'Fecha ' . $when, 'status' => 'not_started', 'dateEnd' => $today->modify($when)->format('Y-m-d H:i:s')], $camila);
        }
        $count = function (string $value) use ($container, $camila): int {
            $definition = new ReportDefinition(
                ChartType::Kpi,
                [new AggregateMeasure('n', MeasureFunction::Count, null, ['dateEnd' => $value])],
            );
            $result = $container->get(ReportRunner::class)->run(new Report('r', 'r', 'Task', $definition), $camila);

            return (int) $result['totals']['n'];
        };

        self::assertSame(2, $count('today()'));
        self::assertSame(1, $count('yesterday()'));
        self::assertSame(1, $count('tomorrow()'));
        self::assertSame(2, $count($today->format('d-m-Y') . ' 10:30'));
        self::assertSame(2, $count($today->format('Y-m-d')));

        $list = new ReportDefinition(ChartType::List, [], filters: ['dateEnd' => ['yesterday()', 'tomorrow()']]);
        self::assertSame(2, $container->get(ReportRunner::class)->run(new Report('l', 'l', 'Task', $list), $camila)['total']);
    }

    public function test_the_summary_counts_pending_overdue_and_completion(): void
    {
        $totals = $this->data('plc-task-summary')['totals'];

        self::assertEquals(['Pendientes' => 2, 'Atrasadas' => 1, 'Cumplimiento' => 0.5], $totals);
    }

    public function test_the_status_chart_names_and_colors_each_status(): void
    {
        $groups = array_column($this->data('plc-task-status')['groups'], null, 'group');

        self::assertSame('Completada', $groups['completed']['groupLabel']);
        self::assertSame('#d63939', $groups['overdue']['groupColor']);
    }

    public function test_the_pending_chart_stacks_by_status_and_names_the_person(): void
    {
        $groups = $this->data('plc-task-people')['groups'];

        self::assertCount(2, $groups);
        self::assertSame(['Camila Soto'], array_values(array_unique(array_column($groups, 'groupLabel'))));
        self::assertNotContains('completed', array_column($groups, 'series'));
    }
}
