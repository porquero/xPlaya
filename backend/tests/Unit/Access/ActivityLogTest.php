<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\ActivityEntry;
use Xplaya\Core\Access\ActivityLog;
use Xplaya\Core\Access\Contract\ActivityGatewayInterface;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;

final class ActivityLogTest extends TestCase
{
    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    private array $inserted = [];

    private function log(array $storedRows = []): ActivityLog
    {
        $this->inserted = [];

        $gateway = $this->createMock(EntityGatewayInterface::class);
        $gateway->method('insert')->willReturnCallback(function (string $table, array $columns): void {
            $this->inserted[] = [$table, $columns];
        });

        $reader = $this->createMock(ActivityGatewayInterface::class);
        $reader->method('findForParent')->willReturn($storedRows);

        $ids = $this->createMock(IdGeneratorInterface::class);
        $ids->method('generate')->willReturn('act-1');

        return new ActivityLog($gateway, $reader, $ids);
    }

    private function meta(bool $recordsHistory = true): EntityMeta
    {
        return new EntityMeta(
            'Pedido',
            'pedido',
            true,
            true,
            [
                new FieldDefinition('name', 'name', FieldType::String, FieldVisibility::Standard),
                new FieldDefinition('totalAmount', 'total_amount', FieldType::Decimal, FieldVisibility::Standard),
                new FieldDefinition('modifiedAt', 'modified_at', FieldType::DateTime, FieldVisibility::System),
            ],
            [],
            new Layout(['name'], ['name']),
            recordsHistory: $recordsHistory,
        );
    }

    private function actor(): UserContext
    {
        return new UserContext('user-1', [], [], UserType::Regular);
    }

    public function test_it_stores_only_the_names_of_the_fields_whose_value_changed(): void
    {
        $log = $this->log();

        $log->recordUpdated(
            $this->meta(),
            'p1',
            ['name' => 'A', 'total_amount' => '10.00', 'modified_at' => '2026-01-01 00:00:00'],
            ['name' => 'B', 'total_amount' => 10, 'modified_at' => '2026-02-02 00:00:00', 'modified_by_id' => 'user-1'],
            $this->actor(),
        );

        self::assertCount(1, $this->inserted);
        self::assertSame('xplaya_record_activity', $this->inserted[0][0]);
        self::assertSame('["name"]', $this->inserted[0][1]['changed_fields']);
        self::assertSame('updated', $this->inserted[0][1]['kind']);
    }

    public function test_an_update_with_no_real_change_writes_nothing(): void
    {
        $log = $this->log();

        $log->recordUpdated($this->meta(), 'p1', ['name' => 'A', 'total_amount' => '10.00'], ['name' => 'A', 'total_amount' => 10], $this->actor());

        self::assertSame([], $this->inserted);
    }

    public function test_an_entity_with_history_off_writes_nothing(): void
    {
        $log = $this->log();
        $meta = $this->meta(recordsHistory: false);

        $log->recordCreated($meta, 'p1', $this->actor());
        $log->recordUpdated($meta, 'p1', ['name' => 'A'], ['name' => 'B'], $this->actor());
        $log->recordDeleted($meta, 'p1', $this->actor());

        self::assertSame([], $this->inserted);
    }

    public function test_entries_come_back_with_their_changed_fields_decoded(): void
    {
        $log = $this->log([[
            'id' => 'a1', 'kind' => 'updated', 'actorUserId' => 'user-1', 'ruleId' => null, 'body' => null,
            'changedFields' => '["name","totalAmount"]', 'createdAt' => '2026-01-01 10:00:00.000000',
        ], [
            'id' => 'a2', 'kind' => 'created', 'actorUserId' => 'user-1', 'ruleId' => null, 'body' => null,
            'changedFields' => null, 'createdAt' => '2026-01-01 09:00:00.000000',
        ]]);

        $entries = $log->entriesFor('Pedido', 'p1', 20);

        self::assertCount(2, $entries);
        self::assertSame(ActivityEntry::UPDATED, $entries[0]->kind);
        self::assertSame(['name', 'totalAmount'], $entries[0]->changedFields);
        self::assertSame([], $entries[1]->changedFields);
    }
}
