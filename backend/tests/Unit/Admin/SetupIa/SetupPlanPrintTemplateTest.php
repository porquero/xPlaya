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
use Xplaya\Core\Infrastructure\Print\TwigPrintTemplateRenderer;

/**
 * The definePrintTemplate operation of a plan: the template is checked with
 * the same sandbox that refuses it when an administrator saves it, against the
 * entities the plan itself creates.
 */
final class SetupPlanPrintTemplateTest extends TestCase
{
    /** @return array<int, array{0: string, 1: string, 2: array<string, mixed>}> */
    private static function model(): array
    {
        return [['op1', 'createEntity', ['name' => 'Venta', 'table' => 'venta']]];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private static function template(array $overrides = [], string $id = 'op2'): array
    {
        return [$id, 'definePrintTemplate', $overrides + ['entity' => 'Venta', 'name' => 'Comprobante', 'body' => '<p>{{ registro.name }}</p>']];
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

        return (new SetupPlanValidator($formulas, RealExpressions::make(), printRenderer: new TwigPrintTemplateRenderer()))
            ->validate($parsed->plan, SchemaSnapshot::fromEntities([], true));
    }

    /** @param array<int, PlanIssue> $issues @return array<int, string> */
    private static function messages(array $issues): array
    {
        return array_map(static fn (PlanIssue $i): string => "{$i->operationId}:{$i->code}: {$i->message}", $issues);
    }

    public function test_the_operation_is_in_the_catalog(): void
    {
        self::assertTrue(OperationCatalog::has('definePrintTemplate'));
        self::assertSame(['entity' => 'string', 'name' => 'string', 'body' => 'string'], OperationCatalog::required('definePrintTemplate'));
    }

    public function test_a_template_for_an_entity_the_plan_creates_is_valid(): void
    {
        $issues = $this->validate([...self::model(), self::template([
            'header' => '<h1>{{ registro.name|upper }}</h1>',
            'footer' => 'Página <span class="xp-page-number"></span> de <span class="xp-page-count"></span>',
            'paperSize' => 'Letter',
            'orientation' => 'landscape',
            'fileName' => 'venta-{{ registro.name|alnum }}',
        ])]);

        self::assertSame([], $issues, implode(' | ', self::messages($issues)));
    }

    public function test_the_entity_must_exist_at_that_point_of_the_plan(): void
    {
        $issues = $this->validate([self::template(['entity' => 'Fantasma'], 'op1')]);

        self::assertSame(['op1:V6'], array_map(static fn (PlanIssue $i): string => "{$i->operationId}:{$i->code}", $issues), implode(' | ', self::messages($issues)));
    }

    public function test_what_the_sandbox_refuses_is_refused_in_the_plan_too(): void
    {
        $issues = $this->validate([...self::model(), self::template(['body' => '{% include "x" %}']), self::template(['name' => 'Otra', 'body' => '{{ registro.name|raw }}'], 'op3')]);

        self::assertSame(['op2:V18', 'op3:V18'], array_map(static fn (PlanIssue $i): string => "{$i->operationId}:{$i->code}", $issues), implode(' | ', self::messages($issues)));
        self::assertStringStartsWith('Cuerpo', $issues[0]->message);
    }

    public function test_paper_and_orientation_must_be_known(): void
    {
        $issues = $this->validate([...self::model(), self::template(['paperSize' => 'A0', 'orientation' => 'diagonal'])]);

        self::assertCount(2, $issues, implode(' | ', self::messages($issues)));
        self::assertStringContainsString('paperSize', $issues[0]->message);
        self::assertStringContainsString('orientation', $issues[1]->message);
    }

    public function test_two_templates_with_the_same_name_for_one_entity_are_refused(): void
    {
        $issues = $this->validate([...self::model(), self::template(), self::template(['name' => 'comprobante'], 'op3')]);

        self::assertSame(['op3:V18'], array_map(static fn (PlanIssue $i): string => "{$i->operationId}:{$i->code}", $issues), implode(' | ', self::messages($issues)));
    }

    public function test_an_empty_body_is_refused(): void
    {
        $issues = $this->validate([...self::model(), self::template(['body' => '   '])]);

        self::assertSame(['op2:V18'], array_map(static fn (PlanIssue $i): string => "{$i->operationId}:{$i->code}", $issues));
    }
}
