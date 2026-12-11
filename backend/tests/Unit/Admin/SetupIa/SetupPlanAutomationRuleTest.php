<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin\SetupIa;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\FormulaEvaluatorInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Admin\SetupIa\OperationCatalog;
use Xplaya\Core\Admin\SetupIa\PlanIssue;
use Xplaya\Core\Admin\SetupIa\SchemaSnapshot;
use Xplaya\Core\Admin\SetupIa\SetupPlanParser;
use Xplaya\Core\Admin\SetupIa\SetupPlanValidator;

/**
 * The addAutomationRule operation of a plan: a rule is checked against the
 * schema as the plan itself would have left it, so a plan can create the
 * entities and the rule that uses them together.
 */
final class SetupPlanAutomationRuleTest extends TestCase
{
    /** @return array<int, array{0: string, 1: string, 2: array<string, mixed>}> */
    private static function salesModel(): array
    {
        return [
            ['op1', 'createEntity', ['name' => 'Producto', 'table' => 'producto']],
            ['op2', 'addField', ['entity' => 'Producto', 'name' => 'stock', 'column' => 'stock', 'type' => 'decimal']],
            ['op3', 'createEntity', ['name' => 'Venta', 'table' => 'venta']],
            ['op4', 'addField', ['entity' => 'Venta', 'name' => 'estado', 'column' => 'estado', 'type' => 'string']],
            ['op5', 'createEntity', ['name' => 'Linea', 'table' => 'linea']],
            ['op6', 'addField', ['entity' => 'Linea', 'name' => 'cantidad', 'column' => 'cantidad', 'type' => 'decimal']],
            ['op7', 'createRelation', ['manyEntity' => 'Linea', 'oneEntity' => 'Venta', 'belongsToName' => 'venta', 'hasManyName' => 'lineas', 'fkColumn' => 'venta_id']],
            ['op8', 'createRelation', ['manyEntity' => 'Linea', 'oneEntity' => 'Producto', 'belongsToName' => 'producto', 'hasManyName' => 'lineas', 'fkColumn' => 'producto_id']],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private static function rule(array $overrides = []): array
    {
        return ['op9', 'addAutomationRule', $overrides + [
            'entity' => 'Venta',
            'name' => 'Venta pagada rebaja stock',
            'event' => 'afterUpdate',
            'conditions' => [
                ['field' => 'estado', 'operator' => 'equals', 'value' => 'Pagada'],
                ['field' => 'estado', 'operator' => 'changed'],
            ],
            'actions' => [
                ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                    ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad'],
                ]],
            ],
        ]];
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $ops
     * @return array<int, PlanIssue>
     */
    private function validate(array $ops): array
    {
        $json = json_encode([
            'version' => 1,
            'resumen' => 'plan de prueba',
            'operaciones' => array_map(
                static fn (array $o): array => ['id' => $o[0], 'op' => $o[1], 'motivo' => 'prueba', 'args' => (object) $o[2]],
                $ops,
            ),
            'supuestos' => [],
            'noSoportado' => [],
        ], JSON_THROW_ON_ERROR);

        $parsed = (new SetupPlanParser())->parse($json);
        self::assertTrue($parsed->isValid(), 'the plan must pass the parser: ' . json_encode(array_map(static fn (PlanIssue $i): array => $i->toArray(), $parsed->issues), JSON_UNESCAPED_UNICODE));
        self::assertNotNull($parsed->plan);

        $formulas = new class implements FormulaEvaluatorInterface {
            public function evaluate(string $script, EntityMeta $meta, array $record): array
            {
                return [];
            }

            public function validate(string $script, EntityMeta $meta): void
            {
            }
        };

        return (new SetupPlanValidator($formulas, RealExpressions::make()))->validate($parsed->plan, SchemaSnapshot::fromEntities([], true));
    }

    /** @param array<int, PlanIssue> $issues @return array<int, string> */
    private static function messages(array $issues): array
    {
        return array_map(static fn (PlanIssue $i): string => "{$i->operationId}:{$i->code}: {$i->message}", $issues);
    }

    public function test_the_operation_is_part_of_the_catalog_with_its_arguments(): void
    {
        self::assertTrue(OperationCatalog::has('addAutomationRule'));
        self::assertSame(['entity', 'name', 'event', 'conditions', 'actions'], array_keys(OperationCatalog::required('addAutomationRule')));
        self::assertSame(['executionMode', 'schedule', 'repeatPolicy'], array_keys(OperationCatalog::optional('addAutomationRule')));
    }

    public function test_a_scheduled_rule_needs_a_schedule_and_eventual_mode(): void
    {
        $base = ['event' => 'scheduled', 'conditions' => [], 'executionMode' => 'eventual', 'schedule' => '0 8 * * *'];

        self::assertSame([], self::messages($this->validate([...self::salesModel(), self::rule($base)])));

        $noSchedule = self::messages($this->validate([...self::salesModel(), self::rule(['schedule' => null] + $base)]));
        self::assertCount(1, $noSchedule);
        self::assertStringContainsString('schedule', $noSchedule[0]);

        $atomic = self::messages($this->validate([...self::salesModel(), self::rule(['executionMode' => 'atomic'] + $base)]));
        self::assertCount(1, $atomic);
        self::assertStringContainsString('eventual', $atomic[0]);

        $changed = self::messages($this->validate([...self::salesModel(), self::rule(['conditions' => [['field' => 'estado', 'operator' => 'changed']]] + $base)]));
        self::assertCount(1, $changed);
        self::assertStringContainsString('no tiene guardado', $changed[0]);
    }

    public function test_a_plan_can_create_entities_and_the_rule_that_uses_them(): void
    {
        self::assertSame([], self::messages($this->validate([...self::salesModel(), self::rule()])));
    }

    public function test_a_rule_may_be_eventual_and_may_have_no_conditions(): void
    {
        self::assertSame([], self::messages($this->validate([...self::salesModel(), self::rule(['executionMode' => 'eventual', 'conditions' => []])])));
    }

    public function test_a_rule_on_an_entity_the_plan_creates_later_is_refused_with_the_usual_hint(): void
    {
        $messages = self::messages($this->validate([self::rule(), ...self::salesModel()]));

        self::assertCount(1, $messages);
        self::assertStringStartsWith('op9:V6:', $messages[0]);
        self::assertStringContainsString('más adelante', $messages[0]);
    }

    public function test_every_problem_of_the_rule_is_reported_against_its_operation_with_its_path(): void
    {
        $messages = self::messages($this->validate([...self::salesModel(), self::rule([
            'conditions' => [['field' => 'inventado', 'operator' => 'changed']],
            'actions' => [['type' => 'adjustField', 'field' => 'estado', 'by' => '1']],
        ])]));

        self::assertCount(2, $messages);
        self::assertStringContainsString('op9:V17: conditions[0].field: "inventado"', $messages[0]);
        self::assertStringContainsString('op9:V17: actions[0].field:', $messages[1]);
    }

    public function test_a_rule_using_a_field_the_plan_never_creates_is_refused(): void
    {
        $messages = self::messages($this->validate([...self::salesModel(), self::rule([
            'actions' => [['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'existencias', 'by' => '-cantidad'],
            ]]],
        ])]));

        self::assertSame(['op9:V17: actions[0].actions[0].field: "existencias" no es un campo de Producto.'], $messages);
    }

    public function test_a_badly_shaped_rule_is_refused(): void
    {
        $messages = self::messages($this->validate([...self::salesModel(), self::rule(['actions' => [['type' => 'teleport']]])]));

        self::assertNotSame([], $messages);
        self::assertStringStartsWith('op9:V17:', $messages[0]);
    }

    public function test_an_unknown_mode_or_empty_name_is_refused(): void
    {
        self::assertStringContainsString('executionMode', self::messages($this->validate([...self::salesModel(), self::rule(['executionMode' => 'maybe'])]))[0]);
        self::assertStringContainsString('name', self::messages($this->validate([...self::salesModel(), self::rule(['name' => '  '])]))[0]);
    }

    public function test_an_eventual_rule_of_a_deletion_that_does_more_than_create_is_refused(): void
    {
        $messages = self::messages($this->validate([...self::salesModel(), self::rule(['event' => 'afterDelete', 'executionMode' => 'eventual'])]));

        self::assertCount(1, $messages);
        self::assertStringContainsString('modo atómico', $messages[0]);
    }

    public function test_a_failed_entity_does_not_pile_up_errors_on_the_rule(): void
    {
        // The entity is invalid (bad table), so it never exists in the simulation; the rule says nothing more about it.
        $ops = self::salesModel();
        $ops[2] = ['op3', 'createEntity', ['name' => 'Venta', 'table' => 'Tabla Mala']];
        $messages = self::messages($this->validate([...$ops, self::rule()]));

        self::assertSame(1, count(array_filter($messages, static fn (string $m): bool => str_starts_with($m, 'op3:'))));
        self::assertSame([], array_filter($messages, static fn (string $m): bool => str_starts_with($m, 'op9:') && str_contains($m, 'V17')));
    }
}
