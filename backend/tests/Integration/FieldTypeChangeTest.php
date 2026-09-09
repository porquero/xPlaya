<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\SchemaJobStatus;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * SchemaSynchronizer::changeFieldType()/contractFieldTypeChange() end to
 * end, through the real container. Unlike SchemaSynchronizerTest
 * (the instant-only path), this is the ONE place that actually
 * exercises genuine Symfony Messenger, Lock and Workflow wiring rather than
 * the hand-coded stand-ins used to smoke-test the SQL/business-logic layer
 * before this file existed - if symfony/messenger, symfony/lock or
 * symfony/workflow are missing from composer.json, or SchemaJobStateMachine/
 * SymfonyLockAdapter/MessengerSchemaJobDispatcher are wired wrong in
 * services.yaml, this is where it fails, not in a private stub.
 *
 * The default Messenger transport is synchronous (no routing configured in
 * framework.yaml), so dispatch() here runs the handler
 * in-process, and the handler's own self-requeue for the next batch runs
 * the same way, recursively, until the job is done - exactly like it will
 * in production until a client needs a real queue.
 *
 * Fixture reload copied from SchemaSynchronizerTest::reloadFixtures().
 */
final class FieldTypeChangeTest extends KernelTestCase
{
    private Connection $connection;
    private SchemaSynchronizer $synchronizer;
    private EntityMetaProviderInterface $entities;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $this->entities = $container->get(EntityMetaProviderInterface::class);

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

    private function seedVendorWithAmount(int $rows): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->addField('Vendor', 'amount', 'amount', FieldType::Int, nullable: true);

        for ($i = 1; $i <= $rows; $i++) {
            $this->connection->executeStatement(
                'INSERT INTO xplaya_vendor (id, amount, created_at, modified_at, deleted) VALUES (?, ?, NOW(), NOW(), 0)',
                ['vend-' . $i, $i * 100],
            );
        }
    }

    public function test_a_field_type_change_backfills_every_row_and_reaches_applied(): void
    {
        $this->seedVendorWithAmount(7);

        $jobId = $this->synchronizer->changeFieldType('Vendor', 'amount', 'amountDecimal', 'amount_decimal', FieldType::Decimal);

        $job = $this->synchronizer->jobStatus($jobId);
        self::assertSame(SchemaJobStatus::Applied->value, $job->getStatus());
        self::assertSame(7, $job->rowsProcessed);
        self::assertSame(7, $job->rowsTotal);

        $values = $this->connection->fetchFirstColumn('SELECT amount_decimal FROM xplaya_vendor ORDER BY id');
        self::assertSame(['100.00', '200.00', '300.00', '400.00', '500.00', '600.00', '700.00'], $values);

        $column = $this->connection->fetchAssociative(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'amount_decimal'",
        );
        self::assertNotFalse($column);
        self::assertSame('YES', $column['IS_NULLABLE']);

        $field = $this->connection->fetchAssociative(
            'SELECT is_ready FROM xplaya_field_definition WHERE column_name = ?',
            ['amount_decimal'],
        );
        self::assertNotFalse($field);
        self::assertSame(1, (int) $field['is_ready']);

        self::assertNotNull($this->entities->get('Vendor')->fieldByLogicalName('amountDecimal'));
    }

    public function test_contracting_before_the_job_is_applied_is_rejected(): void
    {
        // A single row resolves in one batch and would already be applied
        // by the time changeFieldType() returns with the synchronous
        // transport, so this forces the job back to pending afterwards -
        // the other terminal state contractFieldTypeChange() must reject.
        $this->seedVendorWithAmount(1);
        $jobId = $this->synchronizer->changeFieldType('Vendor', 'amount', 'amountDecimal', 'amount_decimal', FieldType::Decimal);

        $this->connection->executeStatement(
            "UPDATE xplaya_schema_job SET status = 'pending' WHERE id = ?",
            [$jobId],
        );

        $this->expectException(\LogicException::class);
        $this->synchronizer->contractFieldTypeChange($jobId);
    }

    public function test_contracting_an_applied_job_deprecates_the_old_field_and_hides_it_from_layout(): void
    {
        $this->seedVendorWithAmount(3);
        $jobId = $this->synchronizer->changeFieldType('Vendor', 'amount', 'amountDecimal', 'amount_decimal', FieldType::Decimal);

        $this->synchronizer->contractFieldTypeChange($jobId);

        $old = $this->connection->fetchAssociative(
            'SELECT deprecated FROM xplaya_field_definition WHERE column_name = ?',
            ['amount'],
        );
        self::assertNotFalse($old);
        self::assertSame(1, (int) $old['deprecated']);

        $meta = $this->entities->get('Vendor');
        self::assertNotNull($meta->fieldByLogicalName('amount'), 'a deprecated field stays a real column');
        self::assertNotContains('amount', $meta->layout->listFields);
        self::assertNotContains('amount', $meta->layout->detailFields);
        self::assertContains('amountDecimal', $meta->layout->listFields);
    }

    public function test_an_unsupported_type_transition_is_rejected_before_touching_the_database(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->addField('Vendor', 'active', 'active', FieldType::Bool, nullable: true);

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->changeFieldType('Vendor', 'active', 'activeDate', 'active_date', FieldType::DateTime);
    }

    /**
     * A single-threaded test cannot observe true concurrency - what it CAN
     * prove is that the real Symfony\Component\Lock wiring is present and
     * functional at all: hold the lock manually first, and confirm
     * SchemaSynchronizer's own attempt to acquire it is refused; the fuller
     * concurrency-between-instances discussion is still open.
     */
    public function test_a_field_type_change_is_rejected_while_the_schema_lock_is_held(): void
    {
        $this->seedVendorWithAmount(2);

        $factory = self::getContainer()->get('test.xplaya.lock_factory');
        $lock = $factory->createLock('xplaya_schema_sync', 300.0);
        self::assertTrue($lock->acquire(false));

        try {
            $this->expectException(\RuntimeException::class);
            $this->synchronizer->changeFieldType('Vendor', 'amount', 'amountDecimal', 'amount_decimal', FieldType::Decimal);
        } finally {
            $lock->release();
        }
    }

    /**
     * allowedTypeTransitions() (B008) is the only way the web UI
     * (SchemaFieldTypeChangePageController) knows which target types a
     * <select> may offer - it has to mirror SUPPORTED_TYPE_TRANSITIONS
     * exactly, or the form could offer a conversion
     * changeFieldType() then rejects after a full round-trip, or hide one
     * that is actually supported.
     */
    public function test_allowed_type_transitions_matches_the_documented_matrix(): void
    {
        self::assertSame(
            [FieldType::Decimal, FieldType::String, FieldType::Text],
            $this->synchronizer->allowedTypeTransitions(FieldType::Int),
        );
        self::assertSame(
            [FieldType::String, FieldType::Text],
            $this->synchronizer->allowedTypeTransitions(FieldType::Decimal),
        );
        self::assertSame([FieldType::Int], $this->synchronizer->allowedTypeTransitions(FieldType::Bool));
        self::assertSame([FieldType::String], $this->synchronizer->allowedTypeTransitions(FieldType::DateTime));

        // Sin entrada en la matriz - deliberadamente vacío, no un error
        // (nada convierte todavía HACIA Int/Decimal/DateTime
        // desde texto libre).
        self::assertSame([], $this->synchronizer->allowedTypeTransitions(FieldType::String));
        self::assertSame([], $this->synchronizer->allowedTypeTransitions(FieldType::Text));
        self::assertSame([], $this->synchronizer->allowedTypeTransitions(FieldType::Id));
        self::assertSame([], $this->synchronizer->allowedTypeTransitions(FieldType::Enum));
    }
}
