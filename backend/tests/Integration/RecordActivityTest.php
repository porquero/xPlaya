<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\ActivityLog;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Query\AggregateCriteria;
use Xplaya\Core\Access\Query\AggregateMeasure;
use Xplaya\Core\Access\Query\MeasureFunction;
use Xplaya\Core\Access\Contract\DataPrivacyInterface;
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
    private ActivityLog $activityLog;
    private DataPrivacyInterface $dataPrivacy;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->entities = $container->get(EntityMetaProviderInterface::class);
        $this->activityLog = $container->get('test.xplaya.activity_log');
        $this->dataPrivacy = $container->get(DataPrivacyInterface::class);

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

    public function test_the_global_search_filters_by_entity_person_and_kind(): void
    {
        $this->newTask();
        $this->dataAccess->create('Account', ['name' => 'Cliente'], $this->camila);
        $other = new UserContext('user-system', ['role-admin'], [], UserType::Regular, isPlatformAdmin: true);
        $this->dataAccess->create('Account', ['name' => 'Otro'], $other);

        self::assertCount(3, $this->activityLog->search(null, null, null, 50));

        $accounts = $this->activityLog->search('Account', null, null, 50);
        self::assertCount(2, $accounts);
        self::assertSame('Account', $accounts[0]->parentType);
        self::assertNotSame('', $accounts[0]->parentId);

        $byCamila = $this->activityLog->search(null, 'user-camila', null, 50);
        self::assertCount(2, $byCamila);

        self::assertCount(0, $this->activityLog->search(null, null, 'deleted', 50));
        self::assertCount(1, $this->activityLog->search('Account', 'user-system', 'created', 50));
    }

    public function test_the_global_search_pages_and_lists_the_authors(): void
    {
        $this->newTask();
        $this->newTask();
        $this->newTask();

        self::assertCount(2, $this->activityLog->search(null, null, null, 2));
        self::assertCount(1, $this->activityLog->search(null, null, null, 2, 2));
        self::assertSame(['user-camila'], $this->activityLog->actorIds());
    }

    public function test_the_activity_can_be_counted_and_grouped_like_any_entity(): void
    {
        $this->newTask();
        $this->newTask();
        $this->dataAccess->create('Account', ['name' => 'Cliente'], $this->camila);

        $result = $this->dataAccess->aggregate(
            'RecordActivity',
            new AggregateCriteria(measures: [new AggregateMeasure('n', MeasureFunction::Count)], groupBy: 'parentType'),
            $this->camila,
        );

        $byEntity = [];
        foreach ($result->rows as $row) {
            $byEntity[$row->group] = $row->values['n'];
        }
        self::assertSame(2, (int) $byEntity['Task']);
        self::assertSame(1, (int) $byEntity['Account']);
    }

    public function test_the_activity_entity_is_read_only_even_for_a_platform_administrator(): void
    {
        $id = $this->newTask();
        $entryId = (string) $this->connection->fetchOne('SELECT id FROM xplaya_record_activity WHERE parent_id = ?', [$id]);
        $root = new UserContext('user-root', [], [], UserType::Regular, isPlatformAdmin: true);

        foreach ([
            fn () => $this->dataAccess->create('RecordActivity', ['parentType' => 'Task', 'parentId' => $id, 'kind' => 'created', 'actorUserId' => 'user-camila'], $root),
            fn () => $this->dataAccess->update('RecordActivity', $entryId, ['body' => 'x'], $root),
            fn () => $this->dataAccess->delete('RecordActivity', $entryId, $root),
        ] as $write) {
            try {
                $write();
                self::fail('A write to the activity entity must be refused.');
            } catch (AccessDeniedException) {
                self::assertTrue(true);
            }
        }

        self::assertNotNull($this->dataAccess->find('RecordActivity', $entryId, $root));
        self::assertFalse($this->dataAccess->canEditAny('RecordActivity', $root));
        self::assertFalse($this->dataAccess->canDeleteAny('RecordActivity', $root));
        self::assertSame([], $this->dataAccess->creatableFieldNames('RecordActivity', $root));
    }

    public function test_a_list_of_activity_names_each_record_and_links_to_it(): void
    {
        $id = $this->newTask();
        $presenter = self::getContainer()->get('test.xplaya.report_result_presenter');
        $result = [
            'chart' => 'list',
            'entity' => 'RecordActivity',
            'columns' => ['parentType', 'parentId'],
            'rows' => [
                ['id' => 'a', 'parentType' => 'Task', 'parentId' => $id],
                ['id' => 'b', 'parentType' => 'Task', 'parentId' => 'no-existe'],
            ],
        ];

        $presented = $presenter->present($result, $this->camila);

        self::assertSame('Revisar', $presented['rows'][0]['parentId']);
        self::assertSame('/entities/Task/' . $id, $presented['cellLinks'][0]['parentId']);
        self::assertSame('no-existe', $presented['rows'][1]['parentId']);
        self::assertArrayNotHasKey(1, $presented['cellLinks']);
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
        self::assertFalse($this->entities->get('Parameter')->recordsHistory);
        self::assertFalse($this->entities->get('Label')->recordsHistory);

        $id = $this->dataAccess->create('Parameter', ['name' => 'Tope', 'code' => 'tope', 'value' => '10'], $this->camila);
        $this->dataAccess->update('Parameter', $id, ['value' => '20'], $this->camila);

        self::assertSame([], $this->activityOf('Parameter', $id));
    }

    public function test_history_can_be_switched_off_and_on_for_a_managed_entity(): void
    {
        self::assertTrue($this->entities->get('Task')->recordsHistory);

        $this->synchronizer->setRecordsHistory('Parameter', true);
        self::assertTrue($this->entities->get('Parameter')->recordsHistory);

        $id = $this->dataAccess->create('Parameter', ['name' => 'Tope', 'code' => 'tope', 'value' => '10'], $this->camila);
        self::assertSame(['created'], array_column($this->activityOf('Parameter', $id), 'kind'));

        $this->synchronizer->setRecordsHistory('Parameter', false);
        $this->dataAccess->update('Parameter', $id, ['value' => '20'], $this->camila);
        self::assertSame(['created'], array_column($this->activityOf('Parameter', $id), 'kind'));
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

    public function test_a_person_can_comment_and_the_comment_is_listed_newest_first(): void
    {
        $id = $this->newTask();
        $meta = $this->entities->get('Task');

        $this->activityLog->recordComment($meta, $id, $this->camila, '  Llamé al cliente.  ');

        $entries = $this->activityLog->entriesFor('Task', $id, 20);

        self::assertSame(['comment', 'created'], array_map(static fn ($e): string => $e->kind, $entries));
        self::assertSame('Llamé al cliente.', $entries[0]->body);
        self::assertSame('user-camila', $entries[0]->actorUserId);
    }

    public function test_an_empty_or_too_long_comment_is_refused(): void
    {
        $id = $this->newTask();
        $meta = $this->entities->get('Task');

        try {
            $this->activityLog->recordComment($meta, $id, $this->camila, "   
 ");
            self::fail('Un comentario vacío debía rechazarse.');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->activityLog->recordComment($meta, $id, $this->camila, str_repeat('a', ActivityLog::MAX_COMMENT_LENGTH + 1));
    }

    public function test_a_comment_on_an_entity_with_history_off_is_refused(): void
    {
        $id = $this->dataAccess->create('Parameter', ['name' => 'Tope', 'code' => 'tope', 'value' => '10'], $this->camila);

        $this->expectException(\LogicException::class);
        $this->activityLog->recordComment($this->entities->get('Parameter'), $id, $this->camila, 'Hola');
    }

    public function test_only_the_author_can_delete_a_comment_and_it_is_a_soft_delete(): void
    {
        $id = $this->newTask();
        $this->activityLog->recordComment($this->entities->get('Task'), $id, $this->camila, 'Mío');
        $commentId = $this->activityLog->entriesFor('Task', $id, 20)[0]->id;

        $other = new UserContext('user-otra', ['role-admin'], [], UserType::Regular);
        self::assertFalse($this->activityLog->deleteOwnComment('Task', $id, $commentId, $other));
        self::assertCount(2, $this->activityLog->entriesFor('Task', $id, 20));

        self::assertTrue($this->activityLog->deleteOwnComment('Task', $id, $commentId, $this->camila));
        self::assertSame(['created'], array_map(static fn ($e): string => $e->kind, $this->activityLog->entriesFor('Task', $id, 20)));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM xplaya_record_activity WHERE id = ? AND deleted = 1', [$commentId]));

        // Un cambio automático o de creación no se puede borrar como comentario.
        $createdId = $this->activityLog->entriesFor('Task', $id, 20)[0]->id;
        self::assertFalse($this->activityLog->deleteOwnComment('Task', $id, $createdId, $this->camila));
    }

    public function test_a_comment_cannot_be_deleted_through_another_record(): void
    {
        $id = $this->newTask();
        $otherId = $this->newTask();
        $this->activityLog->recordComment($this->entities->get('Task'), $id, $this->camila, 'Mío');
        $commentId = $this->activityLog->entriesFor('Task', $id, 20)[0]->id;

        self::assertFalse($this->activityLog->deleteOwnComment('Task', $otherId, $commentId, $this->camila));
    }

    public function test_anonymizing_a_record_replaces_its_comments_with_x_letters(): void
    {
        $id = $this->newTask();
        $this->activityLog->recordComment($this->entities->get('Task'), $id, $this->camila, 'Hablé con Javiera');

        $this->dataPrivacy->anonymizePersonalData('Task', $id, $this->camila);

        $entries = $this->activityLog->entriesFor('Task', $id, 20);
        self::assertSame('comment', $entries[0]->kind);
        self::assertSame(str_repeat('X', mb_strlen('Hablé con Javiera')), $entries[0]->body);
        self::assertSame('user-camila', $entries[0]->actorUserId);
    }
}
