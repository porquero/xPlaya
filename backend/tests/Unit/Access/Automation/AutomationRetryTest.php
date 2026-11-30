<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Automation\ChangeKind;
use Xplaya\Core\Access\Automation\RecordChange;
use Xplaya\Core\Access\Automation\RuleResult;
use Xplaya\Tests\Unit\Access\Automation\Support\AutomationTestCase;

/**
 * Eventual runs: each step is its own transaction, and a failed run can be
 * resumed from the step that failed with the same before and after.
 */
final class AutomationRetryTest extends AutomationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->data->rows['Venta'] = ['v1' => ['estado' => 'Borrador', 'clienteId' => 'c1']];
        $this->data->rows['Cliente'] = ['c1' => ['name' => 'Ana', 'ultimaCompra' => null]];
    }

    private function change(): RecordChange
    {
        return $this->updated('Venta', 'v1', ['estado' => 'Borrador', 'clienteId' => 'c1'], ['estado' => 'Pagada', 'clienteId' => 'c1']);
    }

    /** Two steps: create an exit remembering the previous state, then stamp the customer. */
    private function twoStepRule(string $mode = 'eventual'): string
    {
        return $this->rules->add([
            'name' => 'Dos pasos',
            'executionMode' => $mode,
            'actions' => [
                ['type' => 'createRecord', 'entity' => 'Salida', 'set' => [['field' => 'estado', 'formula' => "previous('estado')"]]],
                ['type' => 'updateRecord', 'relation' => 'cliente', 'set' => [['field' => 'ultimaCompra', 'value' => 'hoy']]],
            ],
        ]);
    }

    public function test_each_eventual_step_is_its_own_transaction_and_an_atomic_rule_opens_none(): void
    {
        $this->twoStepRule('eventual');
        $this->engine->run($this->change(), AutomationMode::Eventual);
        self::assertSame(2, $this->transactions->opened);

        $this->transactions->opened = 0;
        $this->rules->rules = [];
        $this->twoStepRule('atomic');
        $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'A', 'clienteId' => 'c1'], ['estado' => 'B', 'clienteId' => 'c1'], 'k2'), AutomationMode::Atomic);
        self::assertSame(0, $this->transactions->opened, 'the save already is the transaction');
    }

    public function test_a_failed_run_keeps_the_change_that_triggered_it(): void
    {
        $this->twoStepRule();
        $this->data->failOn['update:Cliente#c1'] = 'boom';

        $this->engine->run($this->change(), AutomationMode::Eventual);

        $run = $this->runs->runs['run-1'];
        self::assertSame('failed', $run['status']);
        self::assertSame(2, $run['currentStep']);
        $snapshot = RecordChange::fromSnapshot((string) $run['snapshot'], 'Venta', 'v1', 'k1');
        self::assertSame(ChangeKind::Updated, $snapshot->kind);
        self::assertSame('Borrador', $snapshot->previous()['estado']);
        self::assertSame('Pagada', $snapshot->current()['estado']);
    }

    public function test_retry_resumes_at_the_failed_step_without_repeating_the_finished_ones(): void
    {
        $this->twoStepRule();
        $this->data->failOn['update:Cliente#c1'] = 'boom';
        $this->engine->run($this->change(), AutomationMode::Eventual);
        self::assertCount(1, $this->data->callsOf('create'));

        unset($this->data->failOn['update:Cliente#c1']);
        $result = $this->engine->retry('run-1');

        self::assertSame(RuleResult::DONE, $result->status);
        self::assertCount(1, $this->data->callsOf('create'), 'step 1 was not run again');
        self::assertCount(1, $this->data->callsOf('update'));
        self::assertSame('hoy', $this->data->rows['Cliente']['c1']['ultimaCompra']);
        self::assertSame('done', $this->runs->runs['run-1']['status']);
        self::assertNull($this->runs->runs['run-1']['errorMessage']);
    }

    public function test_retry_runs_with_the_previous_values_the_run_first_saw(): void
    {
        $this->twoStepRule();
        $this->data->failOn['create:Salida'] = 'boom';
        $this->engine->run($this->change(), AutomationMode::Eventual);

        // By now the sale has moved on; the run must not see that.
        $this->data->rows['Venta']['v1']['estado'] = 'Anulada';
        unset($this->data->failOn['create:Salida']);
        $this->engine->retry('run-1');

        self::assertSame('Borrador', $this->data->callsOf('create')[0]['data']['estado']);
    }

    public function test_retry_of_a_failure_that_persists_fails_again_and_can_be_retried_again(): void
    {
        $this->twoStepRule();
        $this->data->failOn['update:Cliente#c1'] = 'boom';
        $this->engine->run($this->change(), AutomationMode::Eventual);

        $again = $this->engine->retry('run-1');
        self::assertSame(RuleResult::FAILED, $again->status);
        self::assertSame(2, $again->step);
        self::assertSame('failed', $this->runs->runs['run-1']['status']);
        self::assertSame(2, $this->runs->runs['run-1']['currentStep']);

        unset($this->data->failOn['update:Cliente#c1']);
        self::assertSame(RuleResult::DONE, $this->engine->retry('run-1')->status);
    }

    public function test_a_broken_definition_can_be_retried_from_the_start_once_the_rule_is_fixed(): void
    {
        $id = $this->rules->add(['name' => 'Rota', 'executionMode' => 'eventual', 'actions' => [['type' => 'teleport']]]);
        $this->engine->run($this->change(), AutomationMode::Eventual);
        self::assertSame(0, $this->runs->runs['run-1']['currentStep']);

        $this->rules->rules[$id]['actions'] = [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'ok']]]];
        $result = $this->engine->retry('run-1');

        self::assertSame(RuleResult::DONE, $result->status);
        self::assertCount(1, $this->data->callsOf('update'));
    }

    public function test_only_a_failed_eventual_run_can_be_retried(): void
    {
        $this->twoStepRule();
        $this->engine->run($this->change(), AutomationMode::Eventual);

        foreach (['run-1', 'run-nope'] as $id) {
            try {
                $this->engine->retry($id);
                self::fail("retrying {$id} must be refused");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_a_run_without_snapshot_or_whose_rule_is_gone_cannot_be_retried(): void
    {
        $id = $this->twoStepRule();
        $this->data->failOn['update:Cliente#c1'] = 'boom';
        $this->engine->run($this->change(), AutomationMode::Eventual);

        $this->runs->runs['run-1']['snapshot'] = null;
        try {
            $this->engine->retry('run-1');
            self::fail('a run recorded without its snapshot cannot be resumed');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('antes de guardar el cambio', $e->getMessage());
        }

        $this->runs->runs['run-1']['snapshot'] = $this->change()->toSnapshot();
        unset($this->rules->rules[$id]);
        $this->expectException(\InvalidArgumentException::class);
        $this->engine->retry('run-1');
    }

    public function test_a_run_that_is_already_being_retried_is_refused(): void
    {
        $this->twoStepRule();
        $this->data->failOn['update:Cliente#c1'] = 'boom';
        $this->engine->run($this->change(), AutomationMode::Eventual);

        $this->runs->runs['run-1']['status'] = 'running';

        $this->expectException(\InvalidArgumentException::class);
        $this->engine->retry('run-1');
    }

    public function test_a_write_during_a_retry_that_loops_back_is_skipped_as_a_cycle(): void
    {
        $this->twoStepRule();
        $this->data->failOn['update:Cliente#c1'] = 'boom';
        $this->engine->run($this->change(), AutomationMode::Eventual);
        unset($this->data->failOn['update:Cliente#c1']);

        $this->data->onWrite = function (): void {
            $results = $this->engine->run($this->change(), AutomationMode::Eventual);
            self::assertSame(RuleResult::REASON_CYCLE, $results[0]->reason, 'the same rule on the same record is already retrying');
        };
        $this->engine->retry('run-1');

        self::assertSame('done', $this->runs->runs['run-1']['status']);
    }
}
