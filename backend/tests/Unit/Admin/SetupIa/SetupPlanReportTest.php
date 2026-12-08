<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin\SetupIa;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\FormulaEvaluatorInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\ReportGatewayInterface;
use Xplaya\Core\Access\Dashboard\Report;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Admin\ReportAdministrator;
use Xplaya\Core\Admin\SetupIa\OperationCatalog;
use Xplaya\Core\Admin\SetupIa\PlanIssue;
use Xplaya\Core\Admin\SetupIa\SchemaSnapshot;
use Xplaya\Core\Admin\SetupIa\SetupPlanParser;
use Xplaya\Core\Admin\SetupIa\SetupPlanValidator;

/**
 * The report, dashboard and placement operations of a plan: a report is checked
 * with the same rules that refuse it when an administrator saves it, against the
 * entities and fields the plan itself creates.
 */
final class SetupPlanReportTest extends TestCase
{
    /** @return array<int, array{0: string, 1: string, 2: array<string, mixed>}> */
    private static function model(): array
    {
        return [
            ['op1', 'createEntity', ['name' => 'Cliente', 'table' => 'cliente']],
            ['op2', 'createEntity', ['name' => 'Venta', 'table' => 'venta']],
            ['op3', 'addField', ['entity' => 'Venta', 'name' => 'monto', 'column' => 'monto', 'type' => 'decimal']],
            ['op4', 'createRelation', ['manyEntity' => 'Venta', 'oneEntity' => 'Cliente', 'belongsToName' => 'cliente', 'hasManyName' => 'ventas', 'fkColumn' => 'cliente_id']],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private static function report(array $overrides = [], string $id = 'op5'): array
    {
        return [$id, 'defineReport', $overrides + [
            'entity' => 'Venta',
            'name' => 'Ventas por mes',
            'chart' => 'bar',
            'measures' => [['alias' => 'total', 'function' => 'sum', 'field' => 'monto']],
            'groupBy' => 'createdAt',
            'groupGranularity' => 'month',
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

        $reports = new ReportAdministrator(
            new class implements ReportGatewayInterface {
                public function insert(Report $report): void
                {
                }

                public function update(Report $report): void
                {
                }

                public function delete(string $id): void
                {
                }

                public function find(string $id): ?Report
                {
                    return null;
                }

                public function findAll(): array
                {
                    return [];
                }
            },
            new class implements EntityMetaProviderInterface {
                public function get(string $entityType): EntityMeta
                {
                    throw new \LogicException('unused');
                }

                public function has(string $entityType): bool
                {
                    return false;
                }

                public function all(): array
                {
                    return [];
                }

                public function invalidate(): void
                {
                }
            },
            new class implements IdGeneratorInterface {
                public function generate(): string
                {
                    return 'id';
                }
            },
        );

        return (new SetupPlanValidator($formulas, RealExpressions::make(), reportAdmin: $reports))
            ->validate($parsed->plan, SchemaSnapshot::fromEntities([], true));
    }

    /** @param array<int, PlanIssue> $issues @return array<int, string> */
    private static function codes(array $issues): array
    {
        return array_map(static fn (PlanIssue $i): string => "{$i->operationId}:{$i->code}", $issues);
    }

    /** @param array<int, PlanIssue> $issues */
    private static function text(array $issues): string
    {
        return implode(' | ', array_map(static fn (PlanIssue $i): string => "{$i->operationId}:{$i->code}: {$i->message}", $issues));
    }

    public function test_the_operations_are_in_the_catalog(): void
    {
        foreach (['defineReport', 'defineDashboard', 'placeReport'] as $op) {
            self::assertTrue(OperationCatalog::has($op), $op);
        }
    }

    public function test_a_report_on_an_entity_and_fields_the_plan_creates_is_valid(): void
    {
        $issues = $this->validate([...self::model(), self::report()]);

        self::assertSame([], $issues, self::text($issues));
    }

    public function test_a_report_that_cannot_work_is_refused_like_when_saved_by_hand(): void
    {
        $issues = $this->validate([
            ...self::model(),
            self::report(['measures' => [['alias' => 'total', 'function' => 'sum', 'field' => 'noExiste']]]),
            self::report(['name' => 'Otro', 'groupGranularity' => 'quarter'], 'op6'),
            self::report(['name' => 'Tercero', 'chart' => 'donut'], 'op7'),
        ]);

        self::assertSame(['op5:V19', 'op6:V19', 'op7:V19'], array_values(array_unique(self::codes($issues))), self::text($issues));
    }

    public function test_a_report_on_a_missing_entity_is_refused(): void
    {
        $issues = $this->validate([self::report(['entity' => 'Fantasma'], 'op1')]);

        self::assertSame(['op1:V6'], self::codes($issues), self::text($issues));
    }

    public function test_two_reports_with_the_same_name_are_refused(): void
    {
        $issues = $this->validate([...self::model(), self::report(), self::report(['name' => 'ventas por mes'], 'op6')]);

        self::assertSame(['op6:V19'], self::codes($issues), self::text($issues));
    }

    public function test_a_dashboard_uses_reports_the_plan_defined_before(): void
    {
        $dashboard = ['op6', 'defineDashboard', ['name' => 'Comercial', 'roles' => ['Ventas'], 'panels' => [['report' => 'Ventas por mes', 'width' => 6, 'drillDown' => true]]]];

        self::assertSame([], $this->validate([...self::model(), self::report(), $dashboard]));

        $issues = $this->validate([...self::model(), $dashboard]);
        self::assertSame(['op6:V19'], self::codes($issues), self::text($issues));
    }

    public function test_a_dashboard_panel_needs_a_width_inside_the_grid(): void
    {
        $issues = $this->validate([...self::model(), self::report(), ['op6', 'defineDashboard', ['name' => 'Comercial', 'panels' => [['report' => 'Ventas por mes', 'width' => 13]]]]]);

        self::assertSame(['op6:V19'], self::codes($issues), self::text($issues));
    }

    public function test_a_report_inside_a_record_needs_one_relation_to_that_entity(): void
    {
        $inside = ['op6', 'placeReport', ['report' => 'Ventas por mes', 'entity' => 'Cliente', 'destination' => 'aboveDetail']];

        self::assertSame([], $this->validate([...self::model(), self::report(), $inside]));

        $issues = $this->validate([...self::model(), self::report(), ['op6', 'placeReport', ['report' => 'Ventas por mes', 'entity' => 'Venta', 'destination' => 'aboveDetail']]]);
        self::assertSame(['op6:V19'], self::codes($issues), self::text($issues));

        self::assertSame([], $this->validate([...self::model(), self::report(), ['op6', 'placeReport', ['report' => 'Ventas por mes', 'entity' => 'Venta', 'destination' => 'aboveList']]]));
    }
}
