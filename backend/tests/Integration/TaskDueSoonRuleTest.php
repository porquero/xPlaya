<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Automation\ScheduledRuleRunner;
use Xplaya\Core\Access\Contract\AutomationEngineInterface;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\MatrixValue;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Http\RecordTasks;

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

    /** @return array<int, array{0: string, 1: string}> Who was told what by a base rule. */
    private function told(string $rule): array
    {
        return array_map(
            static fn (array $row): array => [$row['user_id'], $row['title']],
            $this->connection->fetchAllAssociative('SELECT user_id, title FROM xplaya_notification WHERE rule_id = ? ORDER BY title', [$rule]),
        );
    }

    public function test_it_warns_once_the_tasks_that_just_became_overdue(): void
    {
        $this->task('Vencida', '-5');
        $this->task('Antigua', '-3000');
        $this->task('Pendiente', '+60');
        $this->task('Hecha', '-5', 'completed');
        $this->task('Pospuesta', '-5', 'deferred');

        $this->tick();
        $this->connection->executeStatement("UPDATE xplaya_automation_rule SET next_run_at = '2000-01-01 00:00:00' WHERE event = 'scheduled'");
        $this->tick();

        self::assertSame([['user-camila', 'Tarea atrasada: Vencida']], $this->told('rule-task-overdue'));

        $id = (string) $this->connection->fetchOne("SELECT id FROM xplaya_task WHERE name = 'Vencida'");
        $status = fn (): string => (string) $this->dataAccess->find('Task', $id, $this->camila)['status'];
        self::assertSame('overdue', $status());

        $later = (new \DateTimeImmutable('+2 days'))->format('Y-m-d H:i:s');
        $this->dataAccess->update('Task', $id, ['dateEnd' => $later], $this->camila);
        self::assertSame('not_started', $status(), 'rescheduling clears the overdue state');
    }

    public function test_it_tells_the_assignee_and_later_the_creator_but_not_about_their_own_actions(): void
    {
        $this->task('Propia', '+600');
        $other = $this->connection->fetchOne("SELECT id FROM xplaya_user WHERE id <> 'user-camila' AND deleted = 0 ORDER BY id LIMIT 1");
        $id = $this->dataAccess->create('Task', ['name' => 'Delegada', 'status' => 'not_started', 'assignedUserId' => $other], $this->camila);

        self::assertSame([[$other, 'Tarea asignada: Delegada']], $this->told('rule-task-assigned'));

        $assignee = new UserContext($other, ['role-admin'], [], UserType::Regular);
        $this->dataAccess->update('Task', $id, ['status' => 'completed'], $assignee);

        self::assertSame([['user-camila', 'Tarea completada: Delegada']], $this->told('rule-task-completed'));
    }

    public function test_a_pending_task_offers_a_button_that_completes_it(): void
    {
        [$assignee, $stranger] = $this->connection->fetchFirstColumn("SELECT id FROM xplaya_user WHERE id <> 'user-camila' AND deleted = 0 ORDER BY id LIMIT 2");
        $id = $this->dataAccess->create('Task', ['name' => 'Con botón', 'status' => 'not_started', 'assignedUserId' => $assignee], $this->camila);
        $buttons = fn (): array => $this->dataAccess->find('Task', $id, $this->camila)['quickActions'] ?? [];

        self::assertSame(['complete'], array_column($buttons(), 'code'));
        self::assertSame('user:' . $assignee . ',user:user-camila', $buttons()[0]['who']);

        $press = fn (UserContext $who) => $this->dataAccess->answerAction('Task', $id, ['quickActions' => MatrixValue::withSelected($buttons(), 'complete')], $who);
        try {
            $press(new UserContext($stranger, ['role-admin'], [], UserType::Regular));
            self::fail('someone who neither has nor created the task must not complete it');
        } catch (\Xplaya\Core\Access\Exception\AccessException) {
        }

        $press(new UserContext($assignee, ['role-admin'], [], UserType::Regular));

        self::assertSame('completed', $this->dataAccess->find('Task', $id, $this->camila)['status']);
        self::assertSame([['user-camila', 'Tarea completada: Con botón']], $this->told('rule-task-completed'));

        $this->dataAccess->update('Task', $id, ['status' => 'in_progress'], $this->camila);
        self::assertSame('in_progress', $this->dataAccess->find('Task', $id, $this->camila)['status']);
        self::assertNull(MatrixValue::selectedCode($buttons()), 'reopening offers the button again');
        self::assertCount(1, $buttons());

        $this->dataAccess->update('Task', $id, ['status' => 'completed'], $this->camila);
        self::assertSame([], $buttons(), 'completing by hand withdraws the button');
    }

    public function test_the_tasks_section_offers_to_complete_a_task_only_to_who_may(): void
    {
        $account = $this->dataAccess->create('Account', ['name' => 'Cliente de prueba'], $this->camila);
        $id = $this->dataAccess->create('Task', ['name' => 'Llamar', 'status' => 'not_started', 'assignedUserId' => 'user-camila', 'parentType' => 'Account', 'parentId' => $account], $this->camila);
        $section = self::getContainer()->get(RecordTasks::class);
        $entry = fn (UserContext $who): array => $section->build('Account', $account, $who)['entries'][0];

        self::assertSame(['Completada', false], [$entry($this->camila)['complete'], $entry($this->camila)['done']]);
        self::assertNull($entry(new UserContext('user-other', ['role-admin'], [], UserType::Regular))['complete']);

        $buttons = $this->dataAccess->find('Task', $id, $this->camila)['quickActions'] ?? [];
        $this->dataAccess->answerAction('Task', $id, ['quickActions' => MatrixValue::withSelected($buttons, 'complete')], $this->camila);

        self::assertSame([null, true], [$entry($this->camila)['complete'], $entry($this->camila)['done']]);
    }

    public function test_task_status_is_a_managed_list_and_its_fields_have_spanish_labels(): void
    {
        $values = $this->connection->fetchFirstColumn("SELECT value FROM xplaya_field_enum_value WHERE field_definition_id = 'fd-task-status' AND deleted = 0 ORDER BY sort_order");
        self::assertSame(['not_started', 'in_progress', 'completed', 'deferred', 'overdue'], $values);

        $labels = $this->connection->fetchAllKeyValue("SELECT label_key, label FROM xplaya_label WHERE locale = 'es_ES' AND label_key LIKE 'Task%'");
        self::assertSame('Estado', $labels['Task.status'] ?? null);
        self::assertSame('Fecha final', $labels['Task.dateEnd'] ?? null);
        self::assertSame('Usuario asignado', $labels['Task.assignedUserId'] ?? null);
    }
}
