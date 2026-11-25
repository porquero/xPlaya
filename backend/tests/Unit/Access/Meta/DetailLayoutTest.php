<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Meta;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Meta\DetailLayout;

/**
 * PHP puro, sin base: el fallback es una función de la lista de campos.
 */
final class DetailLayoutTest extends TestCase
{
    /** @return array<int, array<int, string>> nombres por fila */
    private function names(DetailLayout $layout): array
    {
        return array_map(
            static fn ($row): array => array_map(static fn ($cell): string => (string) $cell->name, $row->cells),
            $layout->rows,
        );
    }

    /** @return array<int, array<int, int>> anchos por fila */
    private function widths(DetailLayout $layout): array
    {
        return array_map(
            static fn ($row): array => array_map(static fn ($cell): int => $cell->width, $row->cells),
            $layout->rows,
        );
    }

    public function test_detail_fallback_groups_three_fields_per_row_with_width_four(): void
    {
        $layout = DetailLayout::fallbackFromFieldNames(['a', 'b', 'c', 'd', 'e', 'f', 'g'], DetailLayout::DEFAULT_FIELDS_PER_ROW);

        self::assertSame([['a', 'b', 'c'], ['d', 'e', 'f'], ['g']], $this->names($layout));
        self::assertSame([[4, 4, 4], [4, 4, 4], [4]], $this->widths($layout), 'la última celda conserva el ancho de las demás');
    }

    public function test_small_fallback_groups_two_fields_per_row_with_width_six(): void
    {
        $layout = DetailLayout::fallbackFromFieldNames(['a', 'b', 'c'], DetailLayout::DEFAULT_SMALL_FIELDS_PER_ROW);

        self::assertSame([['a', 'b'], ['c']], $this->names($layout));
        self::assertSame([[6, 6], [6]], $this->widths($layout));
    }

    public function test_a_single_field_keeps_the_same_width_criterion(): void
    {
        self::assertSame([[4]], $this->widths(DetailLayout::fallbackFromFieldNames(['a'], 3)));
        self::assertSame([[6]], $this->widths(DetailLayout::fallbackFromFieldNames(['a'], 2)));
    }

    public function test_no_fields_gives_no_rows(): void
    {
        self::assertSame([], DetailLayout::fallbackFromFieldNames([], 3)->rows);
    }
}
