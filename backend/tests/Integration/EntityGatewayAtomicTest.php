<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Query\QueryFragment;

/**
 * The two operations the automation engine needs from the entity gateway to
 * be correct under concurrency: an adjustment that the database performs in
 * one statement, and a row read that holds a lock.
 *
 * It uses the seeded account 'acct-andes-sur' (credit_limit DECIMAL(14,2),
 * 15000000.00), and a second, independent connection to prove that the lock
 * really blocks another transaction.
 *
 * Fixture reload copied from SystemSettingsTest::reloadFixtures().
 */
final class EntityGatewayAtomicTest extends KernelTestCase
{
    private const TABLE = 'xplaya_account';
    private const ID = 'acct-andes-sur';

    private Connection $connection;
    private EntityGatewayInterface $gateway;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->gateway = $container->get(EntityGatewayInterface::class);

        $this->reloadFixtures();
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

    private function creditLimit(): ?string
    {
        $value = $this->connection->fetchOne('SELECT credit_limit FROM xplaya_account WHERE id = ?', [self::ID]);

        return $value === false || $value === null ? null : (string) $value;
    }

    private function setCreditLimit(?string $value): void
    {
        $this->connection->executeStatement('UPDATE xplaya_account SET credit_limit = ? WHERE id = ?', [$value, self::ID]);
    }

    // ------------------------------------------------------------------
    // adjustNumeric()
    // ------------------------------------------------------------------

    public function test_it_adds_and_subtracts_and_accumulates(): void
    {
        $this->setCreditLimit('100.00');

        $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '25');
        $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '-10.50');
        $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '+0.25');

        self::assertSame('114.75', $this->creditLimit());
    }

    public function test_it_keeps_decimal_precision(): void
    {
        $this->setCreditLimit('0.00');

        // 0.10 + 0.20 is 0.30000000000000004 in floating point.
        $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '0.10');
        $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '0.20');

        self::assertSame('0.30', $this->creditLimit());
    }

    public function test_a_null_column_counts_as_zero(): void
    {
        $this->setCreditLimit(null);

        $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '5');

        self::assertSame('5.00', $this->creditLimit());
    }

    public function test_the_gateway_does_not_decide_whether_a_balance_may_go_negative(): void
    {
        $this->setCreditLimit('3.00');

        $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '-10');

        self::assertSame('-7.00', $this->creditLimit());
    }

    public function test_also_set_columns_are_written_by_the_same_statement(): void
    {
        $this->setCreditLimit('10.00');

        $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '1', ['industry' => 'Adjusted', 'modified_by_id' => 'user-camila']);

        self::assertSame('11.00', $this->creditLimit());
        self::assertSame(
            ['Adjusted', 'user-camila'],
            array_values($this->connection->fetchNumeric('SELECT industry, modified_by_id FROM xplaya_account WHERE id = ?', [self::ID])),
        );
    }

    public function test_a_delta_of_zero_on_an_existing_row_is_not_an_error(): void
    {
        $this->setCreditLimit('10.00');

        $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '0');

        self::assertSame('10.00', $this->creditLimit());
    }

    public function test_an_unknown_row_is_an_error(): void
    {
        $this->expectException(\LogicException::class);
        $this->gateway->adjustNumeric(self::TABLE, 'does-not-exist', 'credit_limit', '1');
    }

    public function test_a_soft_deleted_row_is_an_error_and_is_left_untouched(): void
    {
        $this->setCreditLimit('10.00');
        $this->connection->executeStatement('UPDATE xplaya_account SET deleted = 1 WHERE id = ?', [self::ID]);

        try {
            $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '5');
            self::fail('a deleted row must not be adjustable');
        } catch (\LogicException) {
            // expected
        }

        self::assertSame('10.00', $this->creditLimit());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notPlainNumbers')]
    public function test_a_delta_that_is_not_a_plain_number_is_rejected_before_touching_the_database(string $delta): void
    {
        $this->setCreditLimit('10.00');

        try {
            $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', $delta);
            self::fail("'{$delta}' must be rejected");
        } catch (\InvalidArgumentException) {
            // expected
        }

        self::assertSame('10.00', $this->creditLimit());
    }

    /** @return array<string, array{string}> */
    public static function notPlainNumbers(): array
    {
        return [
            'empty' => [''],
            'scientific notation' => ['1e3'],
            'two signs' => ['--1'],
            'text' => ['abc'],
            'injection attempt' => ['1; DROP TABLE xplaya_account'],
            'comma decimal' => ['1,5'],
            'trailing dot' => ['1.'],
            'leading space' => [' 1'],
            'trailing newline' => ["1\n"],
        ];
    }

    public function test_an_adjustment_rolled_back_with_its_transaction_leaves_the_value_unchanged(): void
    {
        $this->setCreditLimit('100.00');

        $this->connection->beginTransaction();
        $this->gateway->adjustNumeric(self::TABLE, self::ID, 'credit_limit', '50');
        self::assertSame('150.00', $this->creditLimit());
        $this->connection->rollBack();

        self::assertSame('100.00', $this->creditLimit());
    }

    // ------------------------------------------------------------------
    // fetchRowForUpdate()
    // ------------------------------------------------------------------

    public function test_locking_a_row_outside_a_transaction_is_refused(): void
    {
        $this->expectException(\LogicException::class);
        $this->gateway->fetchRowForUpdate(self::TABLE, self::ID, null);
    }

    public function test_inside_a_transaction_it_returns_the_same_row_as_fetch_row(): void
    {
        $this->connection->beginTransaction();
        $locked = $this->gateway->fetchRowForUpdate(self::TABLE, self::ID, null);
        $this->connection->rollBack();

        self::assertNotNull($locked);
        self::assertSame($this->gateway->fetchRow(self::TABLE, self::ID, null), $locked);
        self::assertSame('Constructora Andes Sur SpA', $locked['name']);
    }

    public function test_an_unknown_or_deleted_row_comes_back_as_null(): void
    {
        $this->connection->beginTransaction();
        self::assertNull($this->gateway->fetchRowForUpdate(self::TABLE, 'does-not-exist', null));

        $this->connection->executeStatement('UPDATE xplaya_account SET deleted = 1 WHERE id = ?', [self::ID]);
        self::assertNull($this->gateway->fetchRowForUpdate(self::TABLE, self::ID, null));
        $this->connection->rollBack();
    }

    public function test_a_scope_that_does_not_match_returns_null_and_one_that_matches_returns_the_row(): void
    {
        $this->connection->beginTransaction();

        $outside = new QueryFragment('xplaya_account.assigned_user_id = :scopeUser', ['scopeUser' => 'someone-else']);
        $inside = new QueryFragment('xplaya_account.assigned_user_id = :scopeUser', ['scopeUser' => 'user-rocio']);

        self::assertNull($this->gateway->fetchRowForUpdate(self::TABLE, self::ID, $outside));
        self::assertNotNull($this->gateway->fetchRowForUpdate(self::TABLE, self::ID, $inside));

        $this->connection->rollBack();
    }

    public function test_the_lock_really_blocks_another_connection_until_the_transaction_ends(): void
    {
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $this->connection->beginTransaction();
            $this->gateway->fetchRowForUpdate(self::TABLE, self::ID, null);

            try {
                $other->executeQuery('SELECT id FROM xplaya_account WHERE id = ? FOR UPDATE', [self::ID]);
                self::fail('the second connection should have waited for the lock and timed out');
            } catch (LockWaitTimeoutException) {
                // expected: the row is held by the first transaction
            }

            $this->connection->rollBack();

            self::assertSame(
                self::ID,
                $other->fetchOne('SELECT id FROM xplaya_account WHERE id = ? FOR UPDATE', [self::ID]),
                'once the first transaction ended, the row is free',
            );
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $other->close();
        }
    }
}
