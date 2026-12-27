<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Http\ListSort;

final class ListSortTest extends TestCase
{
    public function test_it_reads_the_remembered_column_and_direction(): void
    {
        self::assertSame(['name', 'desc'], ListSort::remembered('name:desc'));
        self::assertSame(['name', 'asc'], ListSort::remembered('name:cualquiera'));
        self::assertSame([null, 'asc'], ListSort::remembered(''));
    }

    public function test_the_pinned_order_keeps_its_priority_and_skips_unreadable_columns(): void
    {
        self::assertSame(
            ['fecha' => 'desc', 'nombre' => 'asc'],
            ListSort::pinned(['fecha' => 'desc', 'costo' => 'asc', 'nombre' => 'asc'], ['nombre', 'fecha']),
        );
    }
}
