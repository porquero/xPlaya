<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Automation\ValueComparator;

final class ValueComparatorTest extends TestCase
{
    /** @return array<string, array{mixed, mixed}> */
    public static function equalPairs(): array
    {
        return [
            'two nulls' => [null, null],
            'null and empty text' => [null, ''],
            'empty text and empty list' => ['', []],
            'integer and numeric text' => [10, '10'],
            'decimal text and integer' => ['10.00', 10],
            'decimals with different scale' => ['10.5', '10.50'],
            'integer and float' => [1, 1.0],
            'true and 1' => [true, 1],
            'true and "1"' => [true, '1'],
            'false and 0' => [false, 0],
            'false and "false"' => [false, 'false'],
            'same text' => ['Pagada', 'Pagada'],
        ];
    }

    #[DataProvider('equalPairs')]
    public function test_values_that_mean_the_same_are_equal(mixed $a, mixed $b): void
    {
        self::assertTrue(ValueComparator::equals($a, $b));
        self::assertTrue(ValueComparator::equals($b, $a), 'equality is symmetric');
    }

    /** @return array<string, array{mixed, mixed}> */
    public static function differentPairs(): array
    {
        return [
            'different texts' => ['Pagada', 'Anulada'],
            'text is case sensitive' => ['pagada', 'Pagada'],
            'codes with a leading zero are not numbers' => ['007', '7'],
            'scientific notation is not a plain number' => ['1e3', '1000'],
            'zero is a value, not empty' => [0, null],
            'the text "0" is a value, not empty' => ['0', ''],
            'a boolean against text that is not one' => [true, 'abc'],
            'false is a value, not empty' => [false, null],
            'different numbers' => [10, 11],
        ];
    }

    #[DataProvider('differentPairs')]
    public function test_values_that_differ_are_not_equal(mixed $a, mixed $b): void
    {
        self::assertFalse(ValueComparator::equals($a, $b));
        self::assertFalse(ValueComparator::equals($b, $a), 'inequality is symmetric');
    }

    public function test_only_nothing_is_empty(): void
    {
        foreach ([null, '', []] as $empty) {
            self::assertTrue(ValueComparator::isEmpty($empty), var_export($empty, true) . ' is empty');
        }

        foreach ([0, '0', 0.0, false, 'a', [0]] as $filled) {
            self::assertFalse(ValueComparator::isEmpty($filled), var_export($filled, true) . ' is a value');
        }
    }

    public function test_the_words_true_and_false_match_a_yes_no_value_however_it_was_stored(): void
    {
        foreach ([true, 1, '1'] as $stored) {
            self::assertTrue(ValueComparator::equals($stored, 'true'), var_export($stored, true) . ' is true');
            self::assertFalse(ValueComparator::equals($stored, 'false'));
        }
        foreach ([false, 0, '0'] as $stored) {
            self::assertTrue(ValueComparator::equals($stored, 'false'), var_export($stored, true) . ' is false');
            self::assertFalse(ValueComparator::equals($stored, 'true'));
        }
    }
}
