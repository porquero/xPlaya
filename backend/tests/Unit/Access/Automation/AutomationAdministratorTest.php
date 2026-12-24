<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use Xplaya\Core\Access\Automation\AutomationRuleParser;
use Xplaya\Core\Access\Automation\AutomationRuleValidator;
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Admin\AutomationAdministrator;
use Xplaya\Tests\Unit\Access\Automation\Support\AutomationTestCase;

/** The one way a rule gets saved: both stages of validation, then the gateway. */
final class AutomationAdministratorTest extends AutomationTestCase
{
    private AutomationAdministrator $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $ids = new class implements IdGeneratorInterface {
            private int $n = 0;

            public function generate(): string
            {
                return 'rule-new-' . (++$this->n);
            }
        };

        $this->admin = new AutomationAdministrator(
            $this->rules,
            new AutomationRuleParser(),
            new AutomationRuleValidator($this->metas, $this->expressions),
            $ids,
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function validActions(): array
    {
        return [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'tocada']]]];
    }

    private function create(string $name = 'Marca la nota', string $event = 'afterUpdate', string $mode = 'atomic'): string
    {
        return $this->admin->create($name, 'Venta', $event, $mode, [], $this->validActions());
    }

    /** @return array<int, string> */
    private function issuesOf(callable $operation): array
    {
        try {
            $operation();
        } catch (InvalidAutomationRuleException $e) {
            return $e->issues;
        }
        self::fail('the rule should have been refused');
    }

    public function test_a_valid_rule_is_saved_active_and_manual_by_default(): void
    {
        $id = $this->create();

        $rule = $this->admin->find($id);
        self::assertSame(['Marca la nota', 'Venta', 'afterUpdate', 'atomic', true, 'manual'], [$rule['name'], $rule['entityName'], $rule['event'], $rule['executionMode'], $rule['isActive'], $rule['origin']]);
    }

    public function test_the_name_is_trimmed_and_required(): void
    {
        self::assertSame('Marca', $this->admin->find($this->create('  Marca  '))['name']);

        $issues = $this->issuesOf(fn () => $this->create('   '));
        self::assertSame(['name: la regla necesita un nombre.'], $issues);
    }

    public function test_an_unknown_event_mode_or_origin_is_refused_and_nothing_is_saved(): void
    {
        $issues = $this->issuesOf(fn () => $this->admin->create('x', 'Venta', 'beforeSave', 'maybe', [], $this->validActions()));
        self::assertCount(2, $issues);

        $issues = $this->issuesOf(fn () => $this->admin->create('x', 'Venta', 'afterUpdate', 'atomic', [], $this->validActions(), 'robot'));
        self::assertStringStartsWith('origin:', $issues[0]);

        self::assertSame([], $this->admin->all());
    }

    public function test_a_badly_shaped_rule_reports_its_shape_problems_and_is_not_saved(): void
    {
        $issues = $this->issuesOf(fn () => $this->admin->create('x', 'Venta', 'afterUpdate', 'atomic', [['operator' => 'changed']], [['type' => 'teleport']]));

        self::assertGreaterThanOrEqual(2, count($issues));
        self::assertSame([], $this->admin->all());
    }

    public function test_a_well_shaped_rule_about_things_that_do_not_exist_is_refused_by_the_schema_check(): void
    {
        $issues = $this->issuesOf(fn () => $this->admin->create('x', 'Venta', 'afterUpdate', 'atomic', [['field' => 'inventado', 'operator' => 'changed']], $this->validActions()));

        self::assertSame(['conditions[0].field: "inventado" no es un campo de Venta.'], $issues);
        self::assertSame([], $this->admin->all());
    }

    public function test_rules_of_one_entity_get_consecutive_sort_orders(): void
    {
        $first = $this->create('a');
        $second = $this->create('b');

        self::assertSame(0, $this->admin->find($first)['sortOrder']);
        self::assertSame(1, $this->admin->find($second)['sortOrder']);
    }

    public function test_update_validates_again_and_keeps_entity_origin_order_and_activity(): void
    {
        $id = $this->create();
        $this->admin->setActive($id, false);

        $this->admin->update($id, 'Nuevo nombre', 'afterCreate', 'eventual', [], $this->validActions());

        $rule = $this->admin->find($id);
        self::assertSame(['Nuevo nombre', 'afterCreate', 'eventual', false, 'Venta', 'manual', 0], [$rule['name'], $rule['event'], $rule['executionMode'], $rule['isActive'], $rule['entityName'], $rule['origin'], $rule['sortOrder']]);

        $issues = $this->issuesOf(fn () => $this->admin->update($id, 'x', 'afterUpdate', 'atomic', [], [['type' => 'adjustField', 'field' => 'inventado', 'by' => '1']]));
        self::assertNotSame([], $issues);
        self::assertSame('Nuevo nombre', $this->admin->find($id)['name'], 'a refused edit changes nothing');
    }

    public function test_switching_a_rule_on_validates_it_again_but_switching_it_off_never_does(): void
    {
        $id = $this->create();

        // The schema moved on: the rule now talks about a field that is gone.
        $this->rules->rules[$id]['conditions'] = [['field' => 'campoBorrado', 'operator' => 'changed']];

        $this->admin->setActive($id, false);
        self::assertFalse($this->admin->find($id)['isActive']);

        $issues = $this->issuesOf(fn () => $this->admin->setActive($id, true));
        self::assertStringContainsString('campoBorrado', $issues[0]);
        self::assertFalse($this->admin->find($id)['isActive'], 'it stays off');
    }

    public function test_delete_removes_the_rule_and_an_unknown_id_is_an_error(): void
    {
        $id = $this->create();
        $this->admin->delete($id);
        self::assertSame([], $this->admin->all());

        $this->expectException(\LogicException::class);
        $this->admin->delete($id);
    }

    public function test_finding_or_changing_a_rule_that_does_not_exist_is_an_error(): void
    {
        foreach ([
            fn () => $this->admin->find('nope'),
            fn () => $this->admin->setActive('nope', true),
            fn () => $this->admin->update('nope', 'x', 'afterUpdate', 'atomic', [], $this->validActions()),
        ] as $operation) {
            try {
                $operation();
                self::fail('expected a LogicException');
            } catch (\LogicException) {
                self::addToAssertionCount(1);
            }
        }
    }
    public function test_moving_a_rule_swaps_it_with_its_neighbour(): void
    {
        $rules = new \Xplaya\Tests\Unit\Access\Automation\Support\InMemoryRuleGateway();
        foreach (['a', 'b', 'c'] as $order => $id) {
            $rules->insert($id, $id, 'Venta', 'afterUpdate', 'atomic', true, [], [['type' => 'lockRecord']], 'manual', $order);
        }

        $administrator = (new \ReflectionClass(\Xplaya\Core\Admin\AutomationAdministrator::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($administrator, 'rules'))->setValue($administrator, $rules);

        $administrator->move('c', -1, ['a', 'b', 'c']);
        $administrator->move('a', -1, ['a', 'c', 'b']);

        $orders = array_column($rules->findAll(), 'sortOrder', 'id');
        asort($orders);
        self::assertSame(['a', 'c', 'b'], array_keys($orders));
    }

    public function test_reordering_a_group_leaves_the_other_rules_in_their_places(): void
    {
        $rules = new \Xplaya\Tests\Unit\Access\Automation\Support\InMemoryRuleGateway();
        foreach (['a', 'other', 'b', 'c'] as $order => $id) {
            $rules->insert($id, $id, 'Venta', 'afterUpdate', 'atomic', true, [], [['type' => 'lockRecord']], 'manual', $order);
        }

        $administrator = (new \ReflectionClass(\Xplaya\Core\Admin\AutomationAdministrator::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($administrator, 'rules'))->setValue($administrator, $rules);

        $administrator->reorder(['c', 'a', 'b']);

        $orders = array_column($rules->findAll(), 'sortOrder', 'id');
        asort($orders);
        self::assertSame(['c', 'other', 'a', 'b'], array_keys($orders));
    }
}
