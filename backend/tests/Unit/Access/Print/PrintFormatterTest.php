<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Print;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Print\PrintFormatter;
use Xplaya\Core\Access\Text\TextOps;

final class PrintFormatterTest extends TestCase
{
    /** @return iterable<string, array{mixed, array<int, mixed>, string}> */
    public static function numbers(): iterable
    {
        yield 'thousands, default separators' => [1234567.891, [2], '1.234.567,89'];
        yield 'no decimals by default' => [1234.5, [], '1.235'];
        yield 'own separators' => [1234.5, [2, '.', ','], '1,234.50'];
        yield 'numeric string' => ['1500', [0], '1.500'];
        yield 'negative' => [-1234.5, [1], '-1.234,5'];
        yield 'negative zero is zero' => [-0.4, [0], '0'];
        yield 'null' => [null, [2], ''];
        yield 'empty' => ['', [2], ''];
        yield 'not a number' => ['abc', [2], ''];
        yield 'array' => [[1], [2], ''];
        yield 'negative decimals' => [5, [-1], ''];
    }

    /**
     * @param array<int, mixed> $args
     */
    #[DataProvider('numbers')]
    public function test_number(mixed $value, array $args, string $expected): void
    {
        self::assertSame($expected, PrintFormatter::number($value, ...$args));
    }

    public function test_money_percent_and_pad(): void
    {
        self::assertSame('$1.234', PrintFormatter::money(1234));
        self::assertSame('-$1.234,50', PrintFormatter::money(-1234.5, 2));
        self::assertSame('US$ 10', PrintFormatter::money(10, 0, 'US$ '));
        self::assertSame('', PrintFormatter::money(null));
        self::assertSame('12,5%', PrintFormatter::percent(12.5, 1));
        self::assertSame('', PrintFormatter::percent('x'));
        self::assertSame('000123', PrintFormatter::padLeft(123, 6));
        self::assertSame('12345678', PrintFormatter::padLeft(12345678, 6));
        self::assertSame('ababa7', PrintFormatter::padLeft(7, 6, 'ab'));
        self::assertSame('', PrintFormatter::padLeft(null, 6));
    }

    public function test_dates(): void
    {
        self::assertSame('05-03-2026', PrintFormatter::date('2026-03-05'));
        self::assertSame('2026/03/05', PrintFormatter::date('2026-03-05 14:30:00', 'Y/m/d'));
        self::assertSame('14:30', PrintFormatter::time('14:30:55'));
        self::assertSame('05-03-2026 14:30', PrintFormatter::dateTime('2026-03-05 14:30:55'));
        self::assertSame('not-a-date', PrintFormatter::date('not-a-date'));
        self::assertSame('', PrintFormatter::date(null));
    }

    public function test_sum_by_adds_numbers_and_counts_the_rest_as_zero(): void
    {
        $rows = [['subtotal' => '10.5'], ['subtotal' => 4], ['subtotal' => null], ['subtotal' => 'x'], ['otro' => 9]];

        self::assertSame(14.5, PrintFormatter::sumBy($rows, 'subtotal'));
        self::assertSame(0.0, PrintFormatter::sumBy(null, 'subtotal'));
        self::assertSame(0.0, PrintFormatter::sumBy($rows, ''));
    }

    /** @return iterable<string, array{mixed, array<int, mixed>, string}> */
    public static function inWords(): iterable
    {
        yield 'zero' => [0, [], 'cero'];
        yield 'one alone' => [1, [], 'uno'];
        yield 'teens' => [16, [], 'dieciséis'];
        yield 'twenty one alone' => [21, [], 'veintiuno'];
        yield 'thirty one' => [31, [], 'treinta y uno'];
        yield 'one hundred' => [100, [], 'cien'];
        yield 'one hundred one' => [101, [], 'ciento uno'];
        yield 'a thousand has no "un"' => [1000, [], 'mil'];
        yield 'twenty one thousand' => [21000, [], 'veintiún mil'];
        yield 'invoice amount' => [1234, [], 'mil doscientos treinta y cuatro'];
        yield 'five hundred' => [500, [], 'quinientos'];
        yield 'one million' => [1000000, [], 'un millón'];
        yield 'two million and change' => [2500300, [], 'dos millones quinientos mil trescientos'];
        yield 'a billion in Spanish' => [1000000000, [], 'mil millones'];
        yield 'rounded' => [12.6, [], 'trece'];
        yield 'negative' => [-5, [], 'menos cinco'];
        yield 'numeric string' => ['150', [], 'ciento cincuenta'];
        yield 'singular unit' => [1, ['peso'], 'un peso'];
        yield 'plural unit' => [21, ['peso'], 'veintiún pesos'];
        yield 'unit with plural given' => [2, ['dólar', 'dólares'], 'dos dólares'];
        yield 'unit after thousands' => [1000, ['peso'], 'mil pesos'];
        yield 'million takes "de"' => [1000000, ['peso'], 'un millón de pesos'];
        yield 'millions take "de"' => [3000000, ['peso'], 'tres millones de pesos'];
        yield 'zero with unit' => [0, ['peso'], 'cero pesos'];
        yield 'null' => [null, [], ''];
        yield 'not a number' => ['abc', [], ''];
        yield 'too big' => [1e15, [], ''];
    }

    /** @param array<int, mixed> $args */
    #[DataProvider('inWords')]
    public function test_amount_in_words(mixed $value, array $args, string $expected): void
    {
        self::assertSame($expected, PrintFormatter::inWords($value, ...$args));
    }

    public function test_new_text_operations(): void
    {
        self::assertSame('JOSÉ ÑANDÚ', TextOps::upper('José Ñandú'));
        self::assertSame('josé', TextOps::lower('JOSÉ'));
        self::assertSame('Juan Pérez', TextOps::title('juan pérez'));
        self::assertSame('Hola mUNDO', TextOps::capitalize('hola mUNDO'));
        self::assertSame('abc', TextOps::trim('  abc '));
        self::assertSame('ción', TextOps::right('canción', 4));
        self::assertSame('', TextOps::right('canción', 0));
        self::assertSame('', TextOps::right(null, 3));
        self::assertSame('Hola mu…', TextOps::truncate('Hola mundo', 7));
        self::assertSame('Hola', TextOps::truncate('Hola', 7));
        self::assertSame('Hola', TextOps::truncate('Hola mundo', 4, ''));
        self::assertSame('', TextOps::truncate('Hola', -1));
        self::assertSame('Camion', TextOps::ascii('Camión'));
    }
}
