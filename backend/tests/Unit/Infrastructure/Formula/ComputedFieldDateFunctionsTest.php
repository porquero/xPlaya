<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure\Formula;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\RowMapper;
use Xplaya\Core\Infrastructure\Formula\SymfonyFormulaEvaluator;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeEntityMetas;

/** The date functions of the formula catalogue, evaluated through the real evaluator. */
final class ComputedFieldDateFunctionsTest extends TestCase
{
    private SymfonyFormulaEvaluator $evaluator;
    private FakeEntityMetas $metas;

    protected function setUp(): void
    {
        $this->metas = FakeEntityMetas::standard();
        $this->metas->add('Alerta', ['name' => FieldType::String, 'creadaAt' => FieldType::DateTime, 'atendidaAt' => FieldType::DateTime, 'venceAt' => FieldType::DateTime], []);
        $this->evaluator = new SymfonyFormulaEvaluator($this->createStub(EntityGatewayInterface::class), $this->metas, new RowMapper());
    }

    /** @param array<string, mixed> $record */
    private function eval(string $expression, array $record = []): mixed
    {
        return $this->evaluator->evaluateExpression($expression, $this->metas->get('Alerta'), $record);
    }

    public function test_a_deadline_is_the_creation_plus_a_number_of_minutes(): void
    {
        self::assertSame('2026-03-01 10:30:00', $this->eval('addMinutes(creadaAt, 30)', ['creadaAt' => '2026-03-01 10:00:00']));
        self::assertSame('2026-03-01 23:45:00', $this->eval('addHours(creadaAt, 1.5 * 0 + 13)', ['creadaAt' => '2026-03-01 10:45:00']));
        self::assertSame('2026-02-28 10:00:00', $this->eval('addMinutes(creadaAt, -1440)', ['creadaAt' => '2026-03-01 10:00:00']));
    }

    public function test_adding_days_keeps_a_plain_date_plain_and_a_time_a_time(): void
    {
        self::assertSame('2026-03-10', $this->eval("addDays('2026-03-01', 9)"));
        self::assertSame('2026-03-10 08:15:00', $this->eval("addDays('2026-03-01 08:15:00', 9)"));
    }

    public function test_response_time_is_the_difference_in_minutes(): void
    {
        $record = ['creadaAt' => '2026-03-01 10:00:00', 'atendidaAt' => '2026-03-01 11:25:40'];
        self::assertSame(85, $this->eval('diffMinutes(creadaAt, atendidaAt)', $record));
        self::assertSame(-85, $this->eval('diffMinutes(atendidaAt, creadaAt)', $record));
    }

    public function test_difference_in_days_counts_calendar_days(): void
    {
        self::assertSame(1, $this->eval("diffDays('2026-03-01 23:59:00', '2026-03-02 00:01:00')"));
        self::assertSame(30, $this->eval("diffDays('2026-03-01', '2026-03-31')"));
    }

    public function test_a_missing_or_unreadable_date_gives_empty_never_an_error(): void
    {
        self::assertNull($this->eval('addMinutes(creadaAt, 30)', ['creadaAt' => null]));
        self::assertNull($this->eval("addDays('no es fecha', 2)"));
        self::assertNull($this->eval('diffMinutes(creadaAt, atendidaAt)', ['creadaAt' => '2026-03-01 10:00:00', 'atendidaAt' => '']));
        self::assertNull($this->eval("addDays('2026-03-01', 'x')"));
    }

    public function test_a_late_flag_can_be_built_from_the_functions(): void
    {
        $late = "atendidaAt != null and diffMinutes(venceAt, atendidaAt) > 0";
        self::assertTrue($this->eval($late, ['atendidaAt' => '2026-03-01 11:00:00', 'venceAt' => '2026-03-01 10:30:00']));
        self::assertFalse($this->eval($late, ['atendidaAt' => '2026-03-01 10:00:00', 'venceAt' => '2026-03-01 10:30:00']));
    }
}
