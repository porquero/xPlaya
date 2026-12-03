<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure\Formula;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\RowMapper;
use Xplaya\Core\Infrastructure\Formula\SymfonyFormulaEvaluator;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeEntityMetas;

/** The text functions of the formula catalogue, evaluated through the real evaluator. */
final class ComputedFieldTextFunctionsTest extends TestCase
{
    private SymfonyFormulaEvaluator $evaluator;
    private FakeEntityMetas $metas;

    protected function setUp(): void
    {
        $this->metas = FakeEntityMetas::standard();
        $this->metas->add('Item', [
            'name' => FieldType::String, 'marca' => FieldType::String, 'seVendePor' => FieldType::String,
            'esServicio' => FieldType::Bool, 'sku' => FieldType::String,
        ], []);
        $this->evaluator = new SymfonyFormulaEvaluator($this->createStub(EntityGatewayInterface::class), $this->metas, new RowMapper());
    }

    /** @param array<string, mixed> $record */
    private function eval(string $expression, array $record = []): mixed
    {
        return $this->evaluator->evaluateExpression($expression, $this->metas->get('Item'), $record);
    }

    public function test_word_counts_from_one_and_ignores_repeated_spaces(): void
    {
        self::assertSame('de', $this->eval("word('Cambio de aceite', 2)"));
        self::assertSame('', $this->eval("word('Cambio', 2)"));
        self::assertSame('de', $this->eval("word(' Cambio  de ', 2)"));
        self::assertSame('', $this->eval("word('Cambio de', 0)"));
    }

    public function test_left_does_not_cut_an_accented_letter_in_half(): void
    {
        self::assertSame('Ñan', $this->eval("left('Ñandú', 3)"));
        self::assertSame('Ab', $this->eval("left('Ab', 5)"));
    }

    public function test_substr_starts_at_zero_and_is_empty_past_the_end(): void
    {
        self::assertSame('ras', $this->eval("substr('Engrase', 3, 3)"));
        self::assertSame('', $this->eval("substr('Ab', 3, 3)"));
    }

    public function test_len_counts_characters_not_bytes(): void
    {
        self::assertSame(5, $this->eval("len('Ñandú')"));
        self::assertSame(0, $this->eval("len('')"));
    }

    public function test_replace_is_literal_never_a_pattern(): void
    {
        self::assertSame('ab', $this->eval("replace('a-b', '-', '')"));
        self::assertSame('xb', $this->eval("replace('a.b', 'a.', 'x')"));
        self::assertSame('a.b', $this->eval("replace('a.b', '.*', 'x')"), 'a regular expression is just text');
    }

    public function test_alnum_keeps_only_unaccented_letters_and_digits(): void
    {
        self::assertSame('NanduU12', $this->eval("alnum('Ñandú-Ú 1/2')"));
    }

    public function test_every_function_returns_empty_text_for_null_or_empty_input(): void
    {
        $record = ['name' => null];

        foreach (['left(name, 3)', 'substr(name, 0, 3)', 'word(name, 1)', 'replace(name, "a", "b")', 'alnum(name)', "left('', 3)", "alnum('')"] as $expression) {
            self::assertSame('', $this->eval($expression, $record), $expression);
        }
        self::assertSame(0, $this->eval('len(name)', $record));
    }

    public function test_invalid_numbers_give_empty_text_instead_of_an_error(): void
    {
        self::assertSame('', $this->eval("left('Hola', -1)"));
        self::assertSame('', $this->eval("left('Hola', 'abc')"));
        self::assertSame('', $this->eval("substr('Hola', -1, 2)"));
        self::assertSame('', $this->eval("substr('Hola', 1, -2)"));
        self::assertSame('', $this->eval("word('Hola mundo', -1)"));
        self::assertSame('', $this->eval('left(name, null)', ['name' => 'Hola']));
    }

    public function test_the_size_of_a_result_is_capped(): void
    {
        $long = str_repeat('a', 20000);

        self::assertSame(10000, mb_strlen((string) $this->eval('left(name, 20000)', ['name' => $long])));
        self::assertSame(10000, mb_strlen((string) $this->eval('substr(name, 0, 20000)', ['name' => $long])));
        self::assertSame(10000, mb_strlen((string) $this->eval("replace(name, 'a', 'bb')", ['name' => str_repeat('a', 9000)])));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function skuCases(): iterable
    {
        yield 'producto' => [['name' => 'Filtro de aceite', 'marca' => 'STP', 'seVendePor' => 'unidad', 'esServicio' => false], 'FIL-STP-UNI'];
        yield 'servicio de varias palabras (usa la segunda)' => [['name' => 'Cambio de aceite', 'esServicio' => true], 'SER-CAM-DE'];
        yield 'servicio de una palabra corta' => [['name' => 'Engrase', 'esServicio' => true], 'SER-ENG-RAS'];
        yield 'servicio con tilde' => [['name' => 'Alineación', 'esServicio' => true], 'SER-ALI-NEA'];
    }

    /** @param array<string, mixed> $record */
    #[\PHPUnit\Framework\Attributes\DataProvider('skuCases')]
    public function test_the_customer_sku_formula_builds_the_expected_code(array $record, string $expected): void
    {
        $script = "sku: coalesce(sku, upper(
"
            . "  esServicio
"
            . "    ? 'SER-' ~ alnum(left(word(name,1),3)) ~ '-' ~ alnum(word(name,2) != '' ? left(word(name,2),3) : substr(word(name,1),3,3))
"
            . "    : alnum(left(word(name,1),3)) ~ '-' ~ alnum(left(marca,3)) ~ '-' ~ alnum(left(seVendePor,3))
"
            . '))';
        $record += ['marca' => null, 'seVendePor' => null, 'sku' => null];

        $this->evaluator->validate($script, $this->metas->get('Item'));

        self::assertSame(['sku' => $expected], $this->evaluator->evaluate($script, $this->metas->get('Item'), $record));
    }

    public function test_an_expression_can_span_lines_and_a_new_field_starts_a_new_entry(): void
    {
        $script = "# comment\nsku: coalesce(\n  name,\n  'x'\n)\nseVendePor: marca\n  ~ '-'\n  ~ 'y'\n";

        $this->evaluator->validate($script, $this->metas->get('Item'));

        self::assertSame(
            ['sku' => 'Ana', 'seVendePor' => 'M-y'],
            $this->evaluator->evaluate($script, $this->metas->get('Item'), ['name' => 'Ana', 'marca' => 'M']),
        );
    }

    public function test_a_text_without_any_field_still_reports_the_missing_colon(): void
    {
        $this->expectException(\Xplaya\Core\Access\Exception\FormulaException::class);
        $this->expectExceptionMessage('falta ":"');

        $this->evaluator->validate('name ~ marca', $this->metas->get('Item'));
    }
}
