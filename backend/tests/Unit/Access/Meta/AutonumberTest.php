<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Meta;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Meta\Autonumber;

/** How the text of a folio is built from its prefix, padding and number. */
final class AutonumberTest extends TestCase
{
    public function test_the_number_is_padded_with_zeros_after_the_prefix(): void
    {
        self::assertSame('002166', Autonumber::format('', 6, 2166));
        self::assertSame('OC-000097', Autonumber::format('OC-', 6, 97));
    }

    public function test_a_number_wider_than_the_padding_is_written_whole(): void
    {
        self::assertSame('OC-1234567', Autonumber::format('OC-', 4, 1234567));
    }

    public function test_without_padding_the_number_is_written_as_is(): void
    {
        self::assertSame('97', Autonumber::format('', 0, 97));
    }

    public function test_a_prefix_allows_only_letters_digits_and_a_few_symbols(): void
    {
        self::assertTrue(Autonumber::isValidPrefix(''));
        self::assertTrue(Autonumber::isValidPrefix('OC-'));
        self::assertTrue(Autonumber::isValidPrefix('2026/'));
        self::assertFalse(Autonumber::isValidPrefix('OC '));
        self::assertFalse(Autonumber::isValidPrefix("OC'"));
        self::assertFalse(Autonumber::isValidPrefix(str_repeat('A', Autonumber::MAX_PREFIX_LENGTH + 1)));
    }
}
