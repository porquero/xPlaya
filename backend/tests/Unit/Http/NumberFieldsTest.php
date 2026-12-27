<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Http\NumberFields;

final class NumberFieldsTest extends TestCase
{
    public function test_thousands_separator_and_no_trailing_zeros(): void
    {
        self::assertSame('50.000', NumberFields::format('50000.00'));
        self::assertSame('1.234,50', NumberFields::format('1234.5'));
        self::assertSame('0', NumberFields::format('0.00'));
    }

    public function test_a_small_exchange_rate_keeps_its_decimals(): void
    {
        self::assertSame('0,0012', NumberFields::format('0.00120000'));
        self::assertSame('950', NumberFields::format('950.00000000'));
        self::assertSame('0.0012', NumberFields::plain('0.00120000'));
        self::assertSame('950.00', NumberFields::plain('950.00000000'));
    }

    public function test_symbol_is_optional(): void
    {
        self::assertSame('$50.000', NumberFields::format('50000.00', true));
    }

    public function test_a_given_symbol_replaces_the_default_one(): void
    {
        self::assertSame('US$2.000', NumberFields::format('2000.00', 'US$'));
        self::assertSame('€1.234,50', NumberFields::format('1234.5', '€'));
    }

    public function test_non_numeric_value_is_returned_unchanged(): void
    {
        self::assertSame('abc', NumberFields::format('abc'));
    }
}
