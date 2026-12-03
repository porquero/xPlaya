<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Exception\AutomationRuleException;
use Xplaya\Tests\Unit\Access\Automation\Support\AutomationTestCase;

/**
 * The building blocks a task-driven flow needs, with no business rule baked in:
 * a rule reading a parameter, a rule creating a task only once per case, and a
 * rule on the task writing back into the record it came from.
 */
final class AutomationApprovalTasksTest extends AutomationTestCase
{
    private function task(array $overrides = []): array
    {
        return $overrides + ['name' => 'Revisar', 'action' => 'approve', 'status' => 'open', 'parentType' => 'Venta', 'parentId' => 'v1', 'assignedUserId' => 'u-boss'];
    }

    public function test_a_condition_can_read_a_parameter_with_lookup(): void
    {
        $this->data->rows['Parametro']['p1'] = ['id' => 'p1', 'clave' => 'maximo', 'valor' => '10'];
        $this->rules->add([
            'event' => 'afterCreate',
            'conditions' => [['operator' => 'formula', 'expression' => "total > lookup('Parametro', {clave: 'maximo'}, 'valor')"]],
            'actions' => [['type' => 'createRecord', 'entity' => 'Salida', 'set' => [['field' => 'nota', 'value' => 'revisar']]]],
        ]);

        $this->engine->run($this->created('Venta', 'v1', ['total' => '25']), AutomationMode::Atomic);
        $this->engine->run($this->created('Venta', 'v2', ['total' => '5'], 'k2'), AutomationMode::Atomic);

        self::assertCount(1, $this->data->callsOf('create'), 'only the sale above the parameter fires');
    }

    public function test_lookup_without_a_match_is_null_and_with_a_typo_is_a_failure(): void
    {
        $this->rules->add([
            'event' => 'afterCreate',
            'conditions' => [['operator' => 'formula', 'expression' => "lookup('Parametro', {clave: 'otra'}, 'valor') == null"]],
            'actions' => [['type' => 'createRecord', 'entity' => 'Salida', 'set' => [['field' => 'nota', 'value' => 'x']]]],
        ]);
        $this->engine->run($this->created('Venta', 'v1', []), AutomationMode::Atomic);
        self::assertCount(1, $this->data->callsOf('create'));

        $this->rules->add([
            'event' => 'afterCreate',
            'conditions' => [['operator' => 'formula', 'expression' => "lookup('Parametro', {clave: 'a'}, 'noExiste') == null"]],
            'actions' => [['type' => 'createRecord', 'entity' => 'Salida', 'set' => [['field' => 'nota', 'value' => 'y']]]],
        ]);
        $this->expectException(AutomationRuleException::class);
        $this->expectExceptionMessage('"noExiste" no es un campo de Parametro');
        $this->engine->run($this->created('Venta', 'v2', [], 'k2'), AutomationMode::Atomic);
    }

    private function createTaskRule(): void
    {
        $this->rules->add([
            'event' => 'afterCreate',
            'actions' => [[
                'type' => 'createRecord',
                'entity' => 'Task',
                'uniqueBy' => ['action', 'assignedUserId', 'parentId'],
                'as' => 'task',
                'set' => [
                    ['field' => 'name', 'value' => 'Aprobar'],
                    ['field' => 'action', 'value' => 'approve'],
                    ['field' => 'assignedUserId', 'value' => 'u-boss'],
                    ['field' => 'parentType', 'value' => 'Venta'],
                    ['field' => 'parentId', 'formula' => 'id'],
                ],
            ]],
        ]);
    }

    public function test_a_second_creation_for_the_same_case_is_skipped_without_an_error(): void
    {
        $this->createTaskRule();

        $first = $this->engine->run($this->created('Venta', 'v1', []), AutomationMode::Atomic);
        $second = $this->engine->run($this->created('Venta', 'v1', [], 'k2'), AutomationMode::Atomic);

        self::assertCount(1, $this->data->callsOf('create'));
        self::assertTrue($first[0]->done ?? true);
        self::assertCount(1, $second, 'the rule still ran: it did not fail and did not duplicate');
    }

    public function test_a_different_record_a_different_user_or_a_different_action_is_a_different_case(): void
    {
        $this->createTaskRule();
        $this->data->rows['Task']['t0'] = $this->task() + ['id' => 't0'];

        $this->engine->run($this->created('Venta', 'v2', []), AutomationMode::Atomic);
        self::assertCount(1, $this->data->callsOf('create'), 'another origin record gets its own task');

        $this->data->rows['Task']['t0']['action'] = 'notify';
        $this->engine->run($this->created('Venta', 'v1', [], 'k3'), AutomationMode::Atomic);
        self::assertCount(2, $this->data->callsOf('create'), 'the same record with another action is another case');
    }

    public function test_an_alias_still_points_at_the_record_that_was_already_there(): void
    {
        $this->data->rows['Task']['t0'] = $this->task() + ['id' => 't0'];
        $this->rules->add([
            'event' => 'afterCreate',
            'actions' => [
                ['type' => 'createRecord', 'entity' => 'Task', 'as' => 'task', 'uniqueBy' => ['action', 'parentId'], 'set' => [
                    ['field' => 'action', 'value' => 'approve'],
                    ['field' => 'parentId', 'formula' => 'id'],
                ]],
                ['type' => 'createRecord', 'entity' => 'Cliente', 'set' => [['field' => 'name', 'formula' => "created['task']"]]],
            ],
        ]);

        $this->engine->run($this->created('Venta', 'v1', []), AutomationMode::Atomic);

        $creates = $this->data->callsOf('create');
        self::assertCount(1, $creates);
        self::assertSame('t0', $creates[0]['data']['name']);
    }

    public function test_an_empty_comparison_value_does_not_block_the_creation(): void
    {
        $this->data->rows['Task']['t0'] = $this->task(['assignedUserId' => null]) + ['id' => 't0'];
        $this->rules->add([
            'event' => 'afterCreate',
            'actions' => [['type' => 'createRecord', 'entity' => 'Task', 'uniqueBy' => ['assignedUserId'], 'set' => [['field' => 'assignedUserId', 'formula' => 'nota']]]],
        ]);

        $this->engine->run($this->created('Venta', 'v1', ['nota' => null]), AutomationMode::Atomic);

        self::assertCount(1, $this->data->callsOf('create'));
    }

    public function test_a_rule_on_the_task_updates_the_record_it_came_from(): void
    {
        $this->data->rows['Venta']['v1'] = ['estado' => 'pendiente'];
        $this->rules->add([
            'entityName' => 'Task',
            'event' => 'afterUpdate',
            'conditions' => [['field' => 'status', 'operator' => 'changed'], ['field' => 'action', 'operator' => 'equals', 'value' => 'approve']],
            'actions' => [['type' => 'updateRecord', 'relation' => 'parent', 'entity' => 'Venta', 'set' => [['field' => 'estado', 'value' => 'aprobada']]]],
        ]);

        $before = $this->task();
        $this->engine->run($this->updated('Task', 't1', $before, ['status' => 'done'] + $before), AutomationMode::Atomic);

        $updates = $this->data->callsOf('update');
        self::assertCount(1, $updates);
        self::assertSame(['Venta', 'v1'], [$updates[0]['entity'], $updates[0]['id']]);
    }

    public function test_a_task_that_belongs_to_another_kind_of_record_is_not_touched(): void
    {
        $this->rules->add([
            'entityName' => 'Task',
            'event' => 'afterUpdate',
            'conditions' => [],
            'actions' => [['type' => 'updateRecord', 'relation' => 'parent', 'entity' => 'Venta', 'ifMissing' => 'skip', 'set' => [['field' => 'estado', 'value' => 'x']]]],
        ]);

        $before = $this->task(['parentType' => 'Cliente', 'parentId' => 'c1']);
        $this->engine->run($this->updated('Task', 't1', $before, ['status' => 'done'] + $before), AutomationMode::Atomic);

        self::assertSame([], $this->data->callsOf('update'));
    }

    public function test_an_answered_task_stops_blocking_a_new_one_when_unique_while_empty_is_used(): void
    {
        $this->rules->add([
            'event' => 'afterCreate',
            'actions' => [['type' => 'createRecord', 'entity' => 'Task', 'uniqueBy' => ['action', 'parentId'], 'uniqueWhileEmpty' => ['respuesta'], 'set' => [
                ['field' => 'action', 'value' => 'approve'],
                ['field' => 'parentId', 'formula' => 'id'],
            ]]],
        ]);

        $this->data->rows['Task']['t0'] = $this->task() + ['id' => 't0', 'respuesta' => null];
        $this->engine->run($this->created('Venta', 'v1', []), AutomationMode::Atomic);
        self::assertCount(0, $this->data->callsOf('create'), 'an unanswered task blocks the new one');

        $this->data->rows['Task']['t0']['respuesta'] = 'aprobar';
        $this->engine->run($this->created('Venta', 'v1', [], 'k2'), AutomationMode::Atomic);
        self::assertCount(1, $this->data->callsOf('create'), 'once answered, a new case can be created');
    }

    public function test_unique_while_empty_looks_past_the_first_answered_match(): void
    {
        $this->rules->add([
            'event' => 'afterCreate',
            'actions' => [['type' => 'createRecord', 'entity' => 'Task', 'uniqueBy' => ['parentId'], 'uniqueWhileEmpty' => ['respuesta'], 'set' => [
                ['field' => 'parentId', 'formula' => 'id'],
            ]]],
        ]);

        // The newest record (listed first) is answered, an older one is still open.
        $this->data->rows['Task']['t-old'] = $this->task() + ['id' => 't-old', 'respuesta' => null];
        $this->data->rows['Task']['t-new'] = $this->task() + ['id' => 't-new', 'respuesta' => 'aprobar'];

        $this->engine->run($this->created('Venta', 'v1', []), AutomationMode::Atomic);

        self::assertCount(0, $this->data->callsOf('create'));
    }

    public function test_a_list_value_is_joined_into_the_comma_separated_value_of_a_palette_field(): void
    {
        $this->metas->addMeta($this->taskWithPalette());
        $this->rules->add([
            'event' => 'afterCreate',
            'actions' => [['type' => 'createRecord', 'entity' => 'Task', 'set' => [['field' => 'acciones', 'value' => ['aprobar', 'rechazar']]]]],
        ]);

        $this->engine->run($this->created('Venta', 'v1', []), AutomationMode::Atomic);

        self::assertSame('aprobar,rechazar', $this->data->callsOf('create')[0]['data']['acciones']);
    }

    private function taskWithPalette(): \Xplaya\Core\Access\Meta\EntityMeta
    {
        $fields = [
            new \Xplaya\Core\Access\Meta\FieldDefinition('id', 'id', \Xplaya\Core\Access\Meta\FieldType::Id, \Xplaya\Core\Access\Meta\FieldVisibility::System, nullable: false),
            new \Xplaya\Core\Access\Meta\FieldDefinition('name', 'name', \Xplaya\Core\Access\Meta\FieldType::String),
            new \Xplaya\Core\Access\Meta\FieldDefinition('respuesta', 'respuesta', \Xplaya\Core\Access\Meta\FieldType::String),
            new \Xplaya\Core\Access\Meta\FieldDefinition('acciones', 'acciones', \Xplaya\Core\Access\Meta\FieldType::Enum, actionsTarget: 'respuesta'),
        ];

        return new \Xplaya\Core\Access\Meta\EntityMeta(
            name: 'Task',
            table: 'task',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: $fields,
            relations: [],
            layout: new \Xplaya\Core\Access\Meta\Layout(listFields: ['id'], detailFields: ['id']),
        );
    }
}
