<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Automation\ScheduledRuleRunner;
use Xplaya\Core\Access\Contract\AutomationEngineInterface;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Exception\AutomationRuleException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Scheduled rules against a real database: due rules run once per moment,
 * the repeat policy decides whether a record is acted on again, and a rule
 * that is not due is left alone.
 */
final class ScheduledRulesTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private AutomationEngineInterface $engine;
    private AutomationRuleGatewayInterface $rules;
    private SchemaSynchronizer $synchronizer;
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
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $this->runner = $container->get(ScheduledRuleRunner::class);

        $this->reloadFixtures();
        // The system ships a base rule; these tests count only their own.
        $this->connection->executeStatement('DELETE FROM xplaya_automation_rule');
        $this->buildSalesModel();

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

    private function buildSalesModel(): void
    {
        $this->synchronizer->createEntity('Venta', 'venta');
        $this->synchronizer->addField('Venta', 'estado', 'estado', FieldType::String, nullable: true);
        $this->synchronizer->addField('Venta', 'aviso', 'aviso', FieldType::String, nullable: true);
    }

    /** @param array<int, array<string, mixed>> $conditions */
    private function addScheduled(string $id, string $policy, array $conditions = [], string $nextRunAt = '2000-01-01 00:00:00'): void
    {
        $this->rules->insert(
            $id, "Regla {$id}", 'Venta', 'scheduled', 'eventual', true, $conditions,
            [['type' => 'updateRecord', 'set' => [['field' => 'aviso', 'value' => 'revisada']]]],
            'manual', 0, '* * * * *', $policy, $nextRunAt,
        );
    }

    private function revisadas(): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_venta WHERE aviso = 'revisada'");
    }

    private function resetAvisos(): void
    {
        $this->connection->executeStatement('UPDATE xplaya_venta SET aviso = NULL');
    }

    public function test_a_due_rule_acts_on_the_records_that_match_and_moves_to_its_next_moment(): void
    {
        $this->dataAccess->create('Venta', ['name' => 'A', 'estado' => 'Pagada'], $this->camila);
        $this->dataAccess->create('Venta', ['name' => 'B', 'estado' => 'Borrador'], $this->camila);
        $this->addScheduled('r1', 'once', [['field' => 'estado', 'operator' => 'equals', 'value' => 'Pagada']]);

        $reports = $this->runner->runDue(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        self::assertCount(1, $reports);
        self::assertSame(2, $reports[0]['scanned']);
        self::assertSame(1, $reports[0]['done']);
        self::assertSame(1, $reports[0]['skipped']);
        self::assertSame(1, $this->revisadas());

        $rule = $this->rules->find('r1');
        self::assertGreaterThan('2000-01-01 00:00:00', $rule['nextRunAt']);
        self::assertNotNull($rule['lastRunAt']);
    }

    public function test_a_rule_that_is_not_due_is_left_alone(): void
    {
        $this->dataAccess->create('Venta', ['name' => 'A', 'estado' => 'Pagada'], $this->camila);
        $this->addScheduled('r1', 'once', [], '2999-01-01 00:00:00');

        self::assertSame([], $this->runner->runDue(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
        self::assertSame(0, $this->revisadas());
    }

    public function test_once_never_acts_twice_on_the_same_record(): void
    {
        $this->dataAccess->create('Venta', ['name' => 'A'], $this->camila);
        $this->addScheduled('r1', 'once');
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $this->runner->runDue($now);
        $this->resetAvisos();
        $this->connection->executeStatement("UPDATE xplaya_automation_rule SET next_run_at = '2000-01-01 00:00:00'");
        $second = $this->runner->runDue($now);

        self::assertSame(1, $second[0]['skipped']);
        self::assertSame(0, $this->revisadas());
    }

    public function test_each_run_acts_again_on_every_moment(): void
    {
        $this->dataAccess->create('Venta', ['name' => 'A'], $this->camila);
        $this->addScheduled('r1', 'each_run');
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $this->runner->runDue($now);
        $this->resetAvisos();
        $this->connection->executeStatement("UPDATE xplaya_automation_rule SET next_run_at = '2000-01-02 00:00:00'");
        $second = $this->runner->runDue($now);

        self::assertSame(1, $second[0]['done']);
        self::assertSame(1, $this->revisadas());
    }

    public function test_the_claim_is_won_by_only_one_caller(): void
    {
        $this->addScheduled('r1', 'once');

        self::assertTrue($this->rules->claimScheduledRun('r1', '2000-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-01 00:01:00'));
        self::assertFalse($this->rules->claimScheduledRun('r1', '2000-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-01 00:01:00'));
    }

    public function test_run_now_ignores_the_timetable(): void
    {
        $this->dataAccess->create('Venta', ['name' => 'A'], $this->camila);
        $this->addScheduled('r1', 'once', [], '2999-01-01 00:00:00');

        $report = $this->runner->runNow('r1', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        self::assertSame(1, $report['done']);
        self::assertSame('2999-01-01 00:00:00', $this->rules->find('r1')['nextRunAt']);
    }

    public function test_the_validator_rejects_change_conditions_and_atomic_mode_on_a_scheduled_rule(): void
    {
        $admin = self::getContainer()->get(\Xplaya\Core\Admin\AutomationAdministrator::class);
        $actions = [['type' => 'updateRecord', 'set' => [['field' => 'aviso', 'value' => 'x']]]];

        try {
            $admin->create('Mala', 'Venta', 'scheduled', 'eventual', [['field' => 'estado', 'operator' => 'changed']], $actions, schedule: '* * * * *');
            self::fail('A "changed" condition must be rejected.');
        } catch (\Xplaya\Core\Access\Automation\InvalidAutomationRuleException $e) {
            self::assertStringContainsString('no tiene guardado', implode(' ', $e->issues));
        }
        try {
            $admin->create('Mala', 'Venta', 'scheduled', 'atomic', [], $actions, schedule: '* * * * *');
            self::fail('Atomic mode must be rejected.');
        } catch (\Xplaya\Core\Access\Automation\InvalidAutomationRuleException $e) {
            self::assertStringContainsString('eventual', implode(' ', $e->issues));
        }
        try {
            $admin->create('Mala', 'Venta', 'scheduled', 'eventual', [], $actions, schedule: 'no es cron');
            self::fail('A bad schedule must be rejected.');
        } catch (\Xplaya\Core\Access\Automation\InvalidAutomationRuleException $e) {
            self::assertStringContainsString('schedule', implode(' ', $e->issues));
        }

        $id = $admin->create('Buena', 'Venta', 'scheduled', 'eventual', [], $actions, schedule: '0 8 * * *');
        self::assertNotNull($this->rules->find($id)['nextRunAt']);
    }
}
