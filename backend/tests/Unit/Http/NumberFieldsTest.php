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
