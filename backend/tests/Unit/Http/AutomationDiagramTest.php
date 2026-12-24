<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Xplaya\Core\Access\Automation\AutomationRuleParser;
use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\LabelResolver;
use Xplaya\Core\Http\AutomationDiagram;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\LocaleContext;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeEntityMetas;

final class AutomationDiagramTest extends TestCase
{
    public function test_rules_run_inside_the_save_first_and_then_by_sort_order(): void
    {
        $rules = [
            $this->rule('later', 'Venta', 'afterUpdate', 'eventual', 0),
            $this->rule('second', 'Venta', 'afterCreateOrUpdate', 'atomic', 2),
            $this->rule('first', 'Venta', 'afterUpdate', 'atomic', 1),
            $this->rule('other', 'Producto', 'afterUpdate', 'atomic', 0),
            $this->rule('creating', 'Venta', 'afterCreate', 'atomic', 0),
            $this->rule('off', 'Venta', 'afterUpdate', 'atomic', 0, isActive: false),
        ];

        self::assertSame(['first', 'second', 'later'], array_column(AutomationDiagram::inOrder($rules, 'Venta', 'update'), 'id'));
    }

    public function test_it_draws_the_rule_among_the_others_and_the_rules_it_starts(): void
    {
        $rules = [
            $this->rule('total', 'Venta', 'afterUpdate', 'atomic', 0, actions: [
                ['type' => 'reject', 'message' => 'Supera el <crédito>'],
            ], conditions: [['field' => 'total', 'operator' => 'equals', 'value' => '0']]),
            $this->rule('stock', 'Venta', 'afterUpdate', 'atomic', 1, actions: [
                ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                    ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad'],
                ]],
            ]),
            $this->rule('low', 'Producto', 'afterUpdate', 'eventual', 0),
        ];

        [$diagram] = $this->diagram()->build($rules[1], $rules);

        $xml = new \DOMDocument();
        self::assertTrue($xml->loadXML($diagram['xml']));
        self::assertSame('update', $diagram['key']);
        self::assertSame(['total', 'stock'], array_column($diagram['rules'], 'id'));
        self::assertContains('low', $diagram['links'], 'the rule of the product is drawn too');
        self::assertCount(1, $diagram['highlight']);
        self::assertSame('stock', $diagram['links'][$diagram['highlight'][0]]);
        self::assertStringContainsString('<transaction ', $diagram['xml']);
        self::assertStringContainsString('Supera el &lt;crédito&gt;', $diagram['xml']);
    }

    public function test_rules_that_start_each_other_are_drawn_once(): void
    {
        $rules = [$this->rule('self', 'Venta', 'afterUpdate', 'atomic', 0)];

        [$diagram] = $this->diagram()->build($rules[0], $rules);

        self::assertCount(1, $diagram['links']);
    }

    public function test_a_rule_for_creating_and_changing_has_both_processes(): void
    {
        $rules = [$this->rule('both', 'Venta', 'afterCreateOrUpdate', 'atomic', 0)];

        self::assertSame(['create', 'update'], array_column($this->diagram()->build($rules[0], $rules), 'key'));
    }

    private function diagram(): AutomationDiagram
    {
        $gateway = new class implements LabelGatewayInterface {
            public function findAll(string $locale): array
            {
                return [];
            }
        };

        return new AutomationDiagram(FakeEntityMetas::standard(), new AutomationRuleParser(), new Labels(new LabelResolver($gateway), new LocaleContext(new RequestStack(), 'es_ES', ['es_ES'])));
    }

    /**
     * @param array<int, array<string, mixed>>|null $actions
     * @param array<int, array<string, mixed>> $conditions
     * @return array<string, mixed>
     */
    private function rule(string $id, string $entity, string $event, string $mode, int $order, bool $isActive = true, ?array $actions = null, array $conditions = []): array
    {
        return [
            'id' => $id, 'name' => 'Regla ' . $id, 'entityName' => $entity, 'event' => $event, 'executionMode' => $mode,
            'isActive' => $isActive, 'conditions' => $conditions, 'sortOrder' => $order, 'createdAt' => '2026-01-01 00:00:00',
            'actions' => $actions ?? [['type' => 'updateRecord', 'set' => [['field' => $entity === 'Producto' ? 'name' : 'nota', 'value' => 'x']]]],
        ];
    }

    public function test_the_list_groups_rules_that_can_run_together_in_execution_order(): void
    {
        $rule = static fn (string $id, string $event, int $order, string $mode = 'atomic'): array => [
            'id' => $id, 'entityName' => 'Order', 'event' => $event, 'executionMode' => $mode,
            'sortOrder' => $order, 'createdAt' => '2026-01-01', 'schedule' => null,
        ];

        $groups = AutomationDiagram::groups([
            $rule('later', 'afterUpdate', 1),
            $rule('after', 'afterCreate', 0, 'eventual'),
            $rule('gone', 'afterDelete', 0),
            $rule('both', 'afterCreateOrUpdate', 0),
        ]);

        self::assertSame(['save', 'delete'], array_column($groups, 'moment'));
        self::assertSame(['both', 'later', 'after'], array_column($groups[0]['rules'], 'id'));
    }
}
