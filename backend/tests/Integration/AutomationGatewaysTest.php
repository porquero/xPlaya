<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\AutomationRunGatewayInterface;

/**
 * The two persistence gateways of the automation engine, against a real
 * database: the rule store and the run log.
 *
 * The transaction tests are the ones that matter most. The engine will claim
 * runs inside the transaction of a save (atomic mode), and that only works if
 * these PDO gateways really share the connection DBAL opened the transaction
 * on: a rolled-back save must leave no claim behind, and a duplicate claim
 * must not poison the transaction it happens in.
 *
 * Fixture reload copied from SystemSettingsTest::reloadFixtures().
 */
final class AutomationGatewaysTest extends KernelTestCase
{
    private Connection $connection;
    private AutomationRuleGatewayInterface $rules;
    private AutomationRunGatewayInterface $runs;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->rules = $container->get(AutomationRuleGatewayInterface::class);
        $this->runs = $container->get(AutomationRunGatewayInterface::class);

        $this->reloadFixtures();
        // The system ships a base rule; these tests count only their own.
        $this->connection->executeStatement('DELETE FROM xplaya_automation_rule');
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

    // ------------------------------------------------------------------
    // Rules
    // ------------------------------------------------------------------

    /**
     * @param array<mixed> $conditions
     * @param array<mixed> $actions
     */
    private function insertRule(
        string $id,
        string $entity = 'Sale',
        string $event = 'afterUpdate',
        bool $active = true,
        int $sortOrder = 0,
        array $conditions = [],
        array $actions = [],
    ): void {
        $this->rules->insert($id, "Rule {$id}", $entity, $event, 'atomic', $active, $conditions, $actions, 'manual', $sortOrder);
    }

    public function test_a_rule_round_trips_with_its_json_and_defaults(): void
    {
        $conditions = [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'Pagada'],
            ['field' => 'name', 'operator' => 'equals', 'value' => 'Ñandú ✓ /ruta'],
        ];
        $actions = [
            ['type' => 'updateTarget', 'values' => ['note' => 'ok', 'nested' => ['a' => 1, 'b' => [true, null]]]],
        ];

        $this->rules->insert('rule-1', 'Venta pagada', 'Sale', 'afterCreateOrUpdate', 'eventual', true, $conditions, $actions, 'setupIa', 7);

        $rule = $this->rules->find('rule-1');

        self::assertNotNull($rule);
        self::assertSame('rule-1', $rule['id']);
        self::assertSame('Venta pagada', $rule['name']);
        self::assertSame('Sale', $rule['entityName']);
        self::assertSame('afterCreateOrUpdate', $rule['event']);
        self::assertSame('eventual', $rule['executionMode']);
        self::assertTrue($rule['isActive']);
        self::assertSame('setupIa', $rule['origin']);
        self::assertSame(7, $rule['sortOrder']);
        // assertEquals, not assertSame: a database with a native JSON type may
        // reorder the keys of an object, and the order carries no meaning.
        self::assertEquals($conditions, $rule['conditions']);
        self::assertEquals($actions, $rule['actions']);
        self::assertNotSame('', $rule['createdAt']);
    }

    public function test_finding_an_unknown_rule_returns_null(): void
    {
        self::assertNull($this->rules->find('nope'));
    }

    public function test_find_active_returns_only_active_rules_of_the_entity_and_the_events_asked_for(): void
    {
        $this->insertRule('on-update', event: 'afterUpdate');
        $this->insertRule('on-both', event: 'afterCreateOrUpdate');
        $this->insertRule('on-create', event: 'afterCreate');
        $this->insertRule('on-delete', event: 'afterDelete');
        $this->insertRule('inactive', event: 'afterUpdate', active: false);
        $this->insertRule('other-entity', entity: 'Product', event: 'afterUpdate');

        $ids = array_column($this->rules->findActive('Sale', ['afterUpdate', 'afterCreateOrUpdate']), 'id');
        sort($ids);

        self::assertSame(['on-both', 'on-update'], $ids);
    }

    public function test_find_active_with_no_events_returns_nothing(): void
    {
        $this->insertRule('r1');

        self::assertSame([], $this->rules->findActive('Sale', []));
    }

    public function test_find_active_orders_by_sort_order_then_creation_then_id(): void
    {
        $this->insertRule('c', sortOrder: 20);
        $this->insertRule('b', sortOrder: 10);
        $this->insertRule('a', sortOrder: 10);
        $this->insertRule('d', sortOrder: 10);

        // Same sort order: the creation time decides, then the id. Set the
        // times by hand, a real clock would tie within the same second.
        $this->connection->executeStatement("UPDATE xplaya_automation_rule SET created_at = '2026-01-01 00:00:02' WHERE id = 'a'");
        $this->connection->executeStatement("UPDATE xplaya_automation_rule SET created_at = '2026-01-01 00:00:01' WHERE id = 'b'");
        $this->connection->executeStatement("UPDATE xplaya_automation_rule SET created_at = '2026-01-01 00:00:02' WHERE id = 'd'");

        $ids = array_column($this->rules->findActive('Sale', ['afterUpdate']), 'id');

        self::assertSame(['b', 'a', 'd', 'c'], $ids);
    }

    public function test_deactivating_a_rule_removes_it_from_the_active_ones_but_keeps_it_listed(): void
    {
        $this->insertRule('r1');

        $this->rules->setActive('r1', false);

        self::assertSame([], $this->rules->findActive('Sale', ['afterUpdate']));
        self::assertFalse($this->rules->find('r1')['isActive']);
        self::assertCount(1, $this->rules->findAll());

        $this->rules->setActive('r1', true);
        self::assertCount(1, $this->rules->findActive('Sale', ['afterUpdate']));
    }

    public function test_update_changes_the_editable_fields_but_never_the_entity_or_the_origin(): void
    {
        $this->rules->insert('r1', 'Old name', 'Sale', 'afterCreate', 'atomic', true, [], [], 'setupIa', 1);

        $this->rules->update('r1', 'New name', 'afterUpdate', 'eventual', false, [['field' => 'x']], [['type' => 'y']], 9);

        $rule = $this->rules->find('r1');
        self::assertSame('New name', $rule['name']);
        self::assertSame('afterUpdate', $rule['event']);
        self::assertSame('eventual', $rule['executionMode']);
        self::assertFalse($rule['isActive']);
        self::assertSame(9, $rule['sortOrder']);
        self::assertEquals([['field' => 'x']], $rule['conditions']);
        self::assertEquals([['type' => 'y']], $rule['actions']);
        self::assertSame('Sale', $rule['entityName']);
        self::assertSame('setupIa', $rule['origin']);
    }

    public function test_deleting_a_rule_is_a_soft_delete(): void
    {
        $this->insertRule('r1');

        $this->rules->delete('r1');

        self::assertNull($this->rules->find('r1'));
        self::assertSame([], $this->rules->findAll());
        self::assertSame([], $this->rules->findActive('Sale', ['afterUpdate']));
        self::assertSame(
            '1',
            (string) $this->connection->fetchOne("SELECT deleted FROM xplaya_automation_rule WHERE id = 'r1'"),
            'regla 9: the row stays, deleted = 1',
        );
    }

    public function test_a_deleted_rule_cannot_be_updated_or_reactivated(): void
    {
        $this->insertRule('r1', active: false);
        $this->rules->delete('r1');

        $this->rules->update('r1', 'Changed', 'afterCreate', 'atomic', true, [], [], 0);
        $this->rules->setActive('r1', true);

        self::assertSame(
            'Rule r1',
            (string) $this->connection->fetchOne("SELECT name FROM xplaya_automation_rule WHERE id = 'r1'"),
        );
        self::assertSame(
            '0',
            (string) $this->connection->fetchOne("SELECT is_active FROM xplaya_automation_rule WHERE id = 'r1'"),
        );
    }

    public function test_find_all_groups_by_entity_and_event(): void
    {
        $this->insertRule('s-update', entity: 'Sale', event: 'afterUpdate');
        $this->insertRule('p-create', entity: 'Product', event: 'afterCreate');
        $this->insertRule('s-create', entity: 'Sale', event: 'afterCreate');

        self::assertSame(['p-create', 's-create', 's-update'], array_column($this->rules->findAll(), 'id'));
    }

    // ------------------------------------------------------------------
    // Runs
    // ------------------------------------------------------------------

    private function claim(string $id, string $ruleId = 'rule-1', string $recordId = 'rec-1', string $triggerKey = 'k1'): bool
    {
        return $this->runs->claim($id, $ruleId, 'Venta pagada', 'Sale', $recordId, 'afterUpdate', 'atomic', $triggerKey);
    }

    public function test_a_claim_creates_a_running_run_at_step_zero(): void
    {
        self::assertTrue($this->claim('run-1'));

        $run = $this->runs->find('run-1');

        self::assertNotNull($run);
        self::assertSame('rule-1', $run['ruleId']);
        self::assertSame('Venta pagada', $run['ruleName']);
        self::assertSame('Sale', $run['entityName']);
        self::assertSame('rec-1', $run['recordId']);
        self::assertSame('afterUpdate', $run['event']);
        self::assertSame('atomic', $run['executionMode']);
        self::assertSame('k1', $run['triggerKey']);
        self::assertSame('running', $run['status']);
        self::assertSame(0, $run['currentStep']);
        self::assertNull($run['errorMessage']);
        self::assertNull($run['finishedAt']);
    }

    public function test_the_same_rule_record_and_trigger_key_can_only_be_claimed_once(): void
    {
        self::assertTrue($this->claim('run-1'));
        self::assertFalse($this->claim('run-2'), 'the second claim of the same trigger must lose');
        self::assertNull($this->runs->find('run-2'));
    }

    public function test_a_different_trigger_key_record_or_rule_can_be_claimed(): void
    {
        self::assertTrue($this->claim('run-1'));
        self::assertTrue($this->claim('run-2', triggerKey: 'k2'));
        self::assertTrue($this->claim('run-3', recordId: 'rec-2'));
        self::assertTrue($this->claim('run-4', ruleId: 'rule-2'));
    }

    public function test_a_clash_on_the_primary_key_is_an_error_not_a_lost_claim(): void
    {
        self::assertTrue($this->claim('run-1'));

        $this->expectException(\PDOException::class);
        $this->claim('run-1', triggerKey: 'another-key');
    }

    public function test_mark_step_done_and_failed(): void
    {
        $this->claim('run-1');
        $this->claim('run-2', triggerKey: 'k2');

        $this->runs->markStep('run-1', 2);
        self::assertSame(2, $this->runs->find('run-1')['currentStep']);
        self::assertSame('running', $this->runs->find('run-1')['status']);

        $this->runs->markDone('run-1');
        $done = $this->runs->find('run-1');
        self::assertSame('done', $done['status']);
        self::assertNotNull($done['finishedAt']);

        $this->runs->markFailed('run-2', 3, 'Stock insuficiente');
        $failed = $this->runs->find('run-2');
        self::assertSame('failed', $failed['status']);
        self::assertSame(3, $failed['currentStep']);
        self::assertSame('Stock insuficiente', $failed['errorMessage']);
        self::assertNotNull($failed['finishedAt']);
    }

    public function test_a_long_error_message_is_cut_to_what_the_column_holds(): void
    {
        $this->claim('run-1');

        $this->runs->markFailed('run-1', 1, str_repeat('é', 1500));

        $message = $this->runs->find('run-1')['errorMessage'];
        self::assertSame(1000, mb_strlen((string) $message));
    }

    public function test_find_recent_is_newest_first_filters_by_status_and_honors_the_limit(): void
    {
        $this->claim('run-a', triggerKey: 'a');
        $this->claim('run-b', triggerKey: 'b');
        $this->claim('run-c', triggerKey: 'c');
        $this->connection->executeStatement("UPDATE xplaya_automation_run SET started_at = '2026-01-01 00:00:01' WHERE id = 'run-a'");
        $this->connection->executeStatement("UPDATE xplaya_automation_run SET started_at = '2026-01-01 00:00:03' WHERE id = 'run-b'");
        $this->connection->executeStatement("UPDATE xplaya_automation_run SET started_at = '2026-01-01 00:00:02' WHERE id = 'run-c'");
        $this->runs->markFailed('run-c', 1, 'boom');

        self::assertSame(['run-b', 'run-c', 'run-a'], array_column($this->runs->findRecent(), 'id'));
        self::assertSame(['run-c'], array_column($this->runs->findRecent(50, 'failed'), 'id'));
        self::assertSame(['run-b'], array_column($this->runs->findRecent(1), 'id'));
    }

    // ------------------------------------------------------------------
    // The property the atomic mode relies on
    // ------------------------------------------------------------------

    public function test_a_claim_rolled_back_with_its_transaction_leaves_no_row(): void
    {
        $this->connection->beginTransaction();
        self::assertTrue($this->claim('run-1'));
        $this->connection->rollBack();

        self::assertNull($this->runs->find('run-1'), 'the PDO gateway must share the transaction DBAL opened');
        self::assertTrue($this->claim('run-2'), 'and the trigger must be claimable again after the rollback');
    }

    public function test_a_claim_committed_with_its_transaction_stays(): void
    {
        $this->connection->transactional(function (): void {
            self::assertTrue($this->claim('run-1'));
        });

        self::assertNotNull($this->runs->find('run-1'));
    }

    public function test_a_duplicate_claim_does_not_abort_the_transaction_it_happens_in(): void
    {
        $this->connection->beginTransaction();
        self::assertTrue($this->claim('run-1'));
        self::assertFalse($this->claim('run-2'));
        self::assertTrue($this->claim('run-3', triggerKey: 'k2'));
        $this->connection->commit();

        self::assertNotNull($this->runs->find('run-1'));
        self::assertNull($this->runs->find('run-2'));
        self::assertNotNull($this->runs->find('run-3'));
    }

    public function test_a_rule_written_inside_a_transaction_rolls_back_with_it(): void
    {
        $this->connection->beginTransaction();
        $this->insertRule('r1');
        $this->connection->rollBack();

        self::assertNull($this->rules->find('r1'));
    }
}
