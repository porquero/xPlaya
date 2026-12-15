<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use Xplaya\Core\Access\Automation\ActionRunner;
use Xplaya\Core\Access\Automation\AutomationEngine;
use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Automation\AutomationRuleParser;
use Xplaya\Core\Access\Automation\AutomationRuleValidator;
use Xplaya\Core\Access\Automation\ConditionEvaluator;
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;
use Xplaya\Core\Access\Automation\RecordLookup;
use Xplaya\Core\Access\Automation\RuleResult;
use Xplaya\Core\Access\Connector\Connector;
use Xplaya\Core\Access\Connector\ConnectorAuthType;
use Xplaya\Core\Access\Connector\ConnectorNetwork;
use Xplaya\Core\Access\Connector\ConnectorOperation;
use Xplaya\Core\Access\Connector\ConnectorOutbox;
use Xplaya\Core\Access\Connector\OperationParam;
use Xplaya\Core\Access\Connector\OutboundCall;
use Xplaya\Core\Access\Connector\OutboundDispatcher;
use Xplaya\Core\Access\Connector\OutboundRequest;
use Xplaya\Core\Access\Connector\OutboundResponse;
use Xplaya\Core\Access\Contract\ConnectorGatewayInterface;
use Xplaya\Core\Access\Contract\HttpCallerInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\OutboundCallGatewayInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Tests\Unit\Access\Automation\Support\AutomationTestCase;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeConnectors;
use Xplaya\Tests\Unit\Access\Automation\Support\ScriptedCaller;

/**
 * A rule's callConnector action only queues; the dispatcher sends. Everything
 * between them is exercised with the real parser, engine, validator, outbox
 * and dispatcher over in-memory stand-ins.
 */
final class CallConnectorTest extends AutomationTestCase
{
    private FakeConnectors $connectors;

    private FakeQueue $queue;

    private ScriptedCaller $caller;

    private OutboundDispatcher $dispatcher;

    private ConnectorOutbox $outbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connectors = new FakeConnectors();
        $this->queue = new FakeQueue($this->connectors);
        $this->caller = new ScriptedCaller();

        $ids = new class implements IdGeneratorInterface {
            private int $n = 0;

            public function generate(): string
            {
                return 'id-' . (++$this->n);
            }
        };
        $system = new class implements SystemActorProviderInterface {
            public function actor(): UserContext
            {
                return new UserContext('user-system', ['role-system'], [], UserType::Service);
            }
        };

        $this->engine = new AutomationEngine(
            $this->rules,
            $this->runs,
            $this->metas,
            $system,
            $ids,
            new AutomationRuleParser(),
            new ConditionEvaluator($this->expressions),
            new ActionRunner($this->data, $this->data, $this->metas, $this->expressions, 500, 500, null, $this->outbox = new ConnectorOutbox($this->connectors, $this->queue, $ids)),
            $this->transactions,
            new RecordLookup($this->data, $this->metas),
        );

        $this->dispatcher = new OutboundDispatcher(
            $this->queue,
            $this->connectors,
            $this->caller,
            new class implements SecretCipherInterface {
                public function encrypt(string $plain): string
                {
                    return $plain;
                }

                public function decrypt(string $stored): ?string
                {
                    return $stored;
                }
            },
            $this->data,
            $this->metas,
            $this->expressions,
            $system,
        );

        $this->data->rows['Venta'] = ['v1' => ['estado' => 'Borrador', 'aprobada' => true, 'total' => 100, 'nota' => null, 'clienteId' => 'c1']];
    }

    /** @param list<array<string, mixed>> $onSuccess */
    private function addRule(array $onSuccess = []): void
    {
        $this->rules->add([
            'name' => 'Avisar venta',
            'entityName' => 'Venta',
            'event' => 'afterUpdate',
            'actions' => [[
                'type' => 'callConnector',
                'connector' => 'tickets',
                'operation' => 'cambiarEstado',
                'params' => [['field' => 'id', 'formula' => 'id'], ['field' => 'estado', 'formula' => 'estado']],
                'onSuccess' => $onSuccess,
            ]],
        ]);
    }

    private function save(string $key = 'k1'): array
    {
        return $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'Borrador'], ['estado' => 'Pagada'], $key), AutomationMode::Atomic);
    }

    public function test_the_rule_only_queues_and_never_touches_the_network(): void
    {
        $this->addRule();

        $results = $this->save();

        self::assertSame(RuleResult::DONE, $results[0]->status);
        self::assertCount(1, $this->queue->calls);
        self::assertSame([], $this->caller->sent);
        self::assertTrue($this->outbox->takeQueuedFlag(), 'the web layer is told something was queued');
        self::assertFalse($this->outbox->takeQueuedFlag());
        $call = array_values($this->queue->calls)[0];
        self::assertSame('/tickets/v1/estado', $call->requestPath);
        self::assertSame('{"estado":"Pagada"}', $call->requestBody);
    }

    public function test_the_same_trigger_queues_only_once(): void
    {
        $this->addRule();

        $this->save('same-save');
        $this->save('same-save');

        self::assertCount(1, $this->queue->calls);
    }

    public function test_the_dispatcher_sends_with_the_login_and_an_idempotency_key_and_applies_on_success(): void
    {
        $this->addRule([['field' => 'nota', 'value' => 'avisado']]);
        $this->save();

        $report = $this->dispatcher->dispatchDue();

        self::assertSame(1, $report['sent']);
        $request = $this->caller->sent[0];
        self::assertSame('POST', $request->method);
        self::assertSame('https://tickets.ejemplo.cl/api/tickets/v1/estado', $request->url);
        self::assertSame('Bearer secreto', $request->headers['Authorization']);
        self::assertNotEmpty($request->headers['Idempotency-Key']);
        self::assertSame('avisado', $this->data->rows['Venta']['v1']['nota']);
        self::assertSame(OutboundCall::DONE, $this->queue->statusOfFirst());
    }

    public function test_a_temporary_failure_retries_with_a_delay_and_a_permanent_one_is_dropped(): void
    {
        $this->addRule();
        $this->save();

        $this->caller->script = [new OutboundResponse(503, '', 5)];
        $report = $this->dispatcher->dispatchDue(1);
        self::assertSame(1, $report['retried']);
        self::assertSame('failed', $this->queue->statusOfFirst());
        self::assertSame(60, $this->queue->lastDelay);

        $this->queue->makeDue();
        $this->caller->script = [new OutboundResponse(422, '', 5)];
        $report = $this->dispatcher->dispatchDue(1);
        self::assertSame(1, $report['dead']);
        self::assertSame('dead', $this->queue->statusOfFirst());
    }

    public function test_a_network_error_counts_as_temporary_and_attempts_run_out(): void
    {
        $this->addRule();
        $this->save();
        $this->connectors->connector = $this->connectors->connector->withMaxAttempts(2);

        $this->caller->script = [new OutboundResponse(0, '', 5, 'sin respuesta')];
        $this->dispatcher->dispatchDue(1);
        self::assertSame('failed', $this->queue->statusOfFirst());

        $this->queue->makeDue();
        $this->caller->script = [new OutboundResponse(0, '', 5, 'sin respuesta')];
        $report = $this->dispatcher->dispatchDue(1);
        self::assertSame(1, $report['dead']);
        self::assertStringContainsString('agotaron', $this->queue->lastError);
    }

    public function test_retry_after_longer_than_the_schedule_wins(): void
    {
        $this->addRule();
        $this->save();

        $this->caller->script = [new OutboundResponse(429, '', 5, null, 7200)];
        $this->dispatcher->dispatchDue(1);

        self::assertSame(7200, $this->queue->lastDelay);
    }

    public function test_a_later_call_for_the_same_record_waits_for_the_earlier_one(): void
    {
        $this->addRule();
        $this->save('first');
        $this->save('second');
        self::assertCount(2, $this->queue->calls);

        $this->caller->script = [new OutboundResponse(503, '', 5)];
        $this->dispatcher->dispatchDue(1);

        self::assertCount(1, $this->caller->sent, 'the second call must not overtake the first, which is waiting to retry');
    }

    public function test_a_rule_naming_something_that_does_not_exist_fails_at_save_time_of_the_rule(): void
    {
        $validator = new AutomationRuleValidator($this->metas, $this->expressions, $this->connectors);
        $parser = new AutomationRuleParser();

        $rule = fn (array $action) => $parser->parseRule([
            'id' => 'r', 'name' => 'x', 'entityName' => 'Venta', 'event' => 'afterUpdate', 'executionMode' => 'atomic',
            'conditions' => [], 'actions' => [$action + ['type' => 'callConnector', 'connector' => 'tickets', 'operation' => 'cambiarEstado', 'params' => [['field' => 'id', 'formula' => 'id'], ['field' => 'estado', 'formula' => 'estado']]]],
        ]);

        $validator->validate('Venta', 'afterUpdate', AutomationMode::Atomic, $rule([])->conditions, $rule([])->actions);
        self::addToAssertionCount(1);

        foreach ([
            ['connector' => 'otro'],
            ['operation' => 'noExiste'],
            ['params' => [['field' => 'id', 'formula' => 'id']]],
            ['params' => [['field' => 'id', 'formula' => 'id'], ['field' => 'estado', 'formula' => 'estado'], ['field' => 'extra', 'value' => 1]]],
            ['onSuccess' => [['field' => 'campoInexistente', 'value' => 1]]],
        ] as $override) {
            try {
                $parsed = $rule($override);
                $validator->validate('Venta', 'afterUpdate', AutomationMode::Atomic, $parsed->conditions, $parsed->actions);
                self::fail('Should have been rejected: ' . json_encode($override));
            } catch (InvalidAutomationRuleException) {
                self::addToAssertionCount(1);
            }
        }
    }
}

final class FakeQueue implements OutboundCallGatewayInterface
{
    /** @var array<string, OutboundCall> keyed by idempotency key */
    public array $calls = [];

    /** @var array<string, array{status: string, due: bool}> */
    private array $state = [];

    public int $lastDelay = -1;

    public string $lastError = '';

    public function __construct(private readonly FakeConnectors $connectors)
    {
    }

    public function enqueue(OutboundCall $call): bool
    {
        if (isset($this->calls[$call->idempotencyKey])) {
            return false;
        }
        $this->calls[$call->idempotencyKey] = $call;
        $this->state[$call->id] = ['status' => 'pending', 'due' => true, 'attempts' => 0];

        return true;
    }

    public function claimDue(int $limit, int $lockSeconds): array
    {
        $won = [];
        $blocked = [];
        foreach ($this->calls as $call) {
            $s = $this->state[$call->id];
            $recordKey = $call->connectorId . '|' . $call->entityName . '|' . $call->recordId;
            if (in_array($s['status'], ['pending', 'failed'], true)) {
                if (isset($blocked[$recordKey]) || !$s['due']) {
                    $blocked[$recordKey] = true;
                    continue;
                }
                $this->state[$call->id]['status'] = 'sending';
                $this->state[$call->id]['attempts']++;
                $blocked[$recordKey] = true;
                $won[] = new OutboundCall($call->id, $call->connectorId, $call->operationCode, $call->ruleId, $call->entityName, $call->recordId, $call->idempotencyKey, $call->requestPath, $call->requestBody, $call->onSuccess, 'sending', $this->state[$call->id]['attempts']);
            }
        }

        return $won;
    }

    public function markDone(string $id, int $httpStatus, string $responseExcerpt): void
    {
        $this->state[$id]['status'] = 'done';
    }

    public function markFailed(string $id, ?int $httpStatus, string $error, int $delaySeconds): void
    {
        $this->state[$id]['status'] = 'failed';
        $this->state[$id]['due'] = false;
        $this->lastDelay = $delaySeconds;
        $this->lastError = $error;
    }

    public function markDead(string $id, ?int $httpStatus, string $error): void
    {
        $this->state[$id]['status'] = 'dead';
        $this->lastError = $error;
    }

    public function appendNote(string $id, string $note): void
    {
        $this->lastError .= ' ' . $note;
    }

    public function search(?string $status, ?string $connectorId, int $limit, int $offset): array
    {
        return [];
    }

    public function findRow(string $id): ?\Xplaya\Core\Access\Connector\OutboundCallRow
    {
        return null;
    }

    public function requeue(string $id): bool
    {
        return false;
    }

    public function discard(string $id, string $note): bool
    {
        return false;
    }

    public function purgeContent(int $olderThanDays): int
    {
        return 0;
    }

    public function statusOfFirst(): string
    {
        return array_values($this->state)[0]['status'];
    }

    public function makeDue(): void
    {
        foreach ($this->state as $id => $s) {
            $this->state[$id]['due'] = true;
        }
    }
}
