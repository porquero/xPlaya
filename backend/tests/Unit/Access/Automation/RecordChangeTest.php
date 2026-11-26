<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Automation\ChangeKind;
use Xplaya\Core\Access\Automation\RecordChange;

final class RecordChangeTest extends TestCase
{
    public function test_current_is_the_record_after_the_save_and_always_carries_the_id(): void
    {
        $change = new RecordChange('Venta', 'v1', ChangeKind::Updated, ['estado' => 'a'], ['estado' => 'b'], 'k');

        self::assertSame(['estado' => 'b', 'id' => 'v1'], $change->current());
        self::assertSame(['estado' => 'a'], $change->previous());
    }

    public function test_a_creation_has_nothing_before(): void
    {
        $change = new RecordChange('Venta', 'v1', ChangeKind::Created, null, ['estado' => 'a'], 'k');

        self::assertSame([], $change->previous());
    }

    public function test_after_a_deletion_the_current_record_is_the_one_that_was_deleted(): void
    {
        $change = new RecordChange('Venta', 'v1', ChangeKind::Deleted, ['estado' => 'a'], null, 'k');

        self::assertSame(['estado' => 'a', 'id' => 'v1'], $change->current());
    }

    public function test_each_kind_of_change_selects_the_rule_events_it_should(): void
    {
        self::assertSame(['afterCreate', 'afterCreateOrUpdate'], ChangeKind::Created->ruleEvents());
        self::assertSame(['afterUpdate', 'afterCreateOrUpdate'], ChangeKind::Updated->ruleEvents());
        self::assertSame(['afterDelete'], ChangeKind::Deleted->ruleEvents());
    }

    public function test_a_creation_without_the_saved_record_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordChange('Venta', 'v1', ChangeKind::Created, null, null, 'k');
    }

    public function test_an_update_needs_both_sides(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordChange('Venta', 'v1', ChangeKind::Updated, null, ['a' => 1], 'k');
    }

    public function test_a_deletion_without_the_deleted_record_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordChange('Venta', 'v1', ChangeKind::Deleted, null, null, 'k');
    }

    public function test_a_change_without_a_trigger_key_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordChange('Venta', 'v1', ChangeKind::Created, null, ['a' => 1], '');
    }
}
