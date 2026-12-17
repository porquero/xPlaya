<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Automation\ScheduledRuleRunner;
use Xplaya\Core\Access\Contract\AutomationEngineInterface;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;

/**
 * The base rule that warns a task's assignee 15 minutes before its end date:
 * it is seeded with the system, warns once, and skips what should not warn.
 */
final class TaskDueSoonRuleTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private AutomationEngineInterface $engine;
    private AutomationRuleGatewayInterface $rules;
    private ScheduledRuleRunner $runner;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->engine = $container->get(AutomationEngineInterface::class);
        $this->rules = $container->get(AutomationRuleGatewayInterface::class);
        $this->runner = $container->get(ScheduledRuleRunner::class);

        $this->reloadFixtures();

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    private function reloadFixtures(): void
    {
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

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
    }

    private function task(string $name, string $minutesAhead, string $status = 'not_started', ?string $assignee = 'user-camila'): void
    {
        $end = (new \DateTimeImmutable('now'))->modify($minutesAhead . ' minutes')->format('Y-m-d H:i:s');
        $this->dataAccess->create('Task', ['name' => $name, 'status' => $status, 'dateEnd' => $end, 'assignedUserId' => $assignee], $this->camila);
    }

    /** @return array<int, string> */
    private function warned(): array
    {
        return $this->connection->fetchFirstColumn("SELECT title FROM xplaya_notification WHERE rule_id = 'rule-task-due-soon' ORDER BY title");
    }

    private function tick(): void
    {
        $this->runner->runDue(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    public function test_the_rule_ships_with_the_system_as_an_ordinary_editable_rule(): void
    {
        $rule = $this->rules->find('rule-task-due-soon');

        self::assertNotNull($rule);
        self::assertSame('Task', $rule['entityName']);
        self::assertSame('scheduled', $rule['event']);
        self::assertTrue($rule['isActive']);
        self::assertSame('manual', $rule['origin']);
    }

    public function test_it_warns_only_the_tasks_ending_within_fifteen_minutes(): void
    {
        $this->task('Cerca', '+10');
        $this->task('Justo', '+15');
        $this->task('Lejos', '+60');
        $this->task('Ya vencida', '-5');
        $this->task('Completada', '+10', 'completed');
        $this->task('Sin asignado', '+10', 'not_started', null);

        $this->tick();

        self::assertSame(['Tarea por vencer: Cerca', 'Tarea por vencer: Justo'], $this->warned());
    }

    public function test_it_warns_once_per_task_however_many_times_it_runs(): void
    {
        $this->task('Cerca', '+10');

        $this->tick();
        $this->connection->executeStatement("UPDATE xplaya_automation_rule SET next_run_at = '2000-01-01 00:00:00'");
        $this->tick();

        self::assertCount(1, $this->warned());
    }

    public function test_task_status_is_a_managed_list_and_its_fields_have_spanish_labels(): void
    {
        $values = $this->connection->fetchFirstColumn("SELECT value FROM xplaya_field_enum_value WHERE field_definition_id = 'fd-task-status' AND deleted = 0 ORDER BY sort_order");
        self::assertSame(['not_started', 'in_progress', 'completed', 'deferred'], $values);

        $labels = $this->connection->fetchAllKeyValue("SELECT label_key, label FROM xplaya_label WHERE locale = 'es_ES' AND label_key LIKE 'Task%'");
        self::assertSame('Estado', $labels['Task.status'] ?? null);
        self::assertSame('Fecha final', $labels['Task.dateEnd'] ?? null);
        self::assertSame('Usuario asignado', $labels['Task.assignedUserId'] ?? null);
    }
}
