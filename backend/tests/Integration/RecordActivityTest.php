<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * El historial de actividad de un registro, de punta a punta contra una base
 * real: qué deja cada escritura de DataAccess y qué no.
 *
 * Recarga de fixtures copiada de TaskActionsTest.
 */
final class RecordActivityTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private EntityMetaProviderInterface $entities;
    private SchemaSynchronizer $synchronizer;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->entities = $container->get(EntityMetaProviderInterface::class);

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);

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
        $this->entities->invalidate();

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    /** @return array<int, array<string, mixed>> */
    private function activityOf(string $type, string $id): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT kind, actor_user_id, changed_fields FROM xplaya_record_activity WHERE parent_type = ? AND parent_id = ? AND deleted = 0 ORDER BY created_at, id',
            [$type, $id],
        );
    }

    private function newTask(): string
    {
        return $this->dataAccess->create('Task', ['name' => 'Revisar', 'status' => 'not_started'], $this->camila);
    }

    public function test_creating_a_record_leaves_a_created_entry_by_its_actor(): void
    {
        $id = $this->newTask();

        $entries = $this->activityOf('Task', $id);

        self::assertCount(1, $entries);
        self::assertSame('created', $entries[0]['kind']);
        self::assertSame('user-camila', $entries[0]['actor_user_id']);
    }

    public function test_an_update_records_only_the_names_of_the_fields_that_really_changed(): void
    {
        $id = $this->newTask();

        // 'name' cambia de verdad; 'status' llega con el mismo valor que ya tenía.
        $this->dataAccess->update('Task', $id, ['name' => 'Revisar contrato', 'status' => 'not_started'], $this->camila);

        $entries = $this->activityOf('Task', $id);

        self::assertSame(['created', 'updated'], array_column($entries, 'kind'));
        self::assertSame(['name'], json_decode((string) $entries[1]['changed_fields'], true));
    }

    public function test_an_update_that_changes_nothing_leaves_no_entry(): void
    {
        $id = $this->newTask();

        $this->dataAccess->update('Task', $id, ['name' => 'Revisar', 'status' => 'not_started'], $this->camila);
        $this->dataAccess->update('Task', $id, [], $this->camila);

        self::assertSame(['created'], array_column($this->activityOf('Task', $id), 'kind'));
    }

    public function test_deleting_a_record_leaves_a_deleted_entry(): void
    {
        $id = $this->newTask();

        $this->dataAccess->delete('Task', $id, $this->camila);

        self::assertSame(['created', 'deleted'], array_column($this->activityOf('Task', $id), 'kind'));
    }

    public function test_a_catalog_entity_with_history_off_leaves_nothing(): void
    {
        self::assertFalse($this->entities->get('Parametro')->recordsHistory);
        self::assertFalse($this->entities->get('Label')->recordsHistory);

        $id = $this->dataAccess->create('Parametro', ['name' => 'Tope', 'clave' => 'tope', 'valor' => '10'], $this->camila);
        $this->dataAccess->update('Parametro', $id, ['valor' => '20'], $this->camila);

        self::assertSame([], $this->activityOf('Parametro', $id));
    }

    public function test_history_can_be_switched_off_and_on_for_a_managed_entity(): void
    {
        self::assertTrue($this->entities->get('Task')->recordsHistory);

        $this->synchronizer->setRecordsHistory('Parametro', true);
        self::assertTrue($this->entities->get('Parametro')->recordsHistory);

        $id = $this->dataAccess->create('Parametro', ['name' => 'Tope', 'clave' => 'tope', 'valor' => '10'], $this->camila);
        self::assertSame(['created'], array_column($this->activityOf('Parametro', $id), 'kind'));

        $this->synchronizer->setRecordsHistory('Parametro', false);
        $this->dataAccess->update('Parametro', $id, ['valor' => '20'], $this->camila);
        self::assertSame(['created'], array_column($this->activityOf('Parametro', $id), 'kind'));
    }

    public function test_a_failed_write_leaves_no_entry_behind(): void
    {
        try {
            // 'status' fuera del catálogo: el guardado entero se rechaza.
            $this->dataAccess->create('Task', ['name' => 'Roto', 'status' => 'no_existe'], $this->camila);
            self::fail('Se esperaba que el alta se rechazara.');
        } catch (\Throwable) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM xplaya_record_activity'));
    }
}
