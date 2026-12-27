<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Import\CsvCell;

final class CsvCellTest extends TestCase
{
    public function test_a_cell_that_would_run_as_a_formula_is_neutralized_and_comes_back(): void
    {
        foreach (['=1+1', '@SUM(A1)', '+cmd|x', '-2+3*A1', "\t=1"] as $value) {
            self::assertSame("'" . $value, CsvCell::neutralize($value));
            self::assertSame($value, CsvCell::restore("'" . $value));
        }
    }

    public function test_numbers_phones_and_text_stay_as_they_are(): void
    {
        foreach (['-5', '-1.234,50', '+56 9 1234-5678', 'Texto = normal', "'comillas'", ''] as $value) {
            self::assertSame($value, CsvCell::neutralize($value));
            self::assertSame($value, CsvCell::restore($value));
        }
    }
}
