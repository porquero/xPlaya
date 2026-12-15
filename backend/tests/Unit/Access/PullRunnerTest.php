<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Connector\ConnectorOperation;
use Xplaya\Core\Access\Connector\OutboundResponse;
use Xplaya\Core\Access\Connector\PullConfig;
use Xplaya\Core\Access\Connector\PullReport;
use Xplaya\Core\Access\Connector\PullRunner;
use Xplaya\Core\Access\Contract\PullGatewayInterface;
use Xplaya\Core\Access\Contract\ScheduleCalculatorInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Contract\TimeZoneProviderInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeConnectors;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeDataAccess;
use Xplaya\Tests\Unit\Access\Automation\Support\ScriptedCaller;

final class PullRunnerTest extends TestCase
{
    private FakeConnectors $connectors;

    private ScriptedCaller $caller;

    private FakeDataAccess $data;

    private MemoryPulls $pulls;

    private PullRunner $runner;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-01-01 10:00:00', new \DateTimeZone('UTC'));
        $this->connectors = new FakeConnectors();
        $this->caller = new ScriptedCaller();
        $this->data = new FakeDataAccess();
        $this->pulls = new MemoryPulls();

        $problems = [];
        $config = PullConfig::fromJson(json_encode([
            'schedule' => '*/5 * * * *',
            'itemsPath' => 'data.tickets',
            'entity' => 'Producto',
            'externalIdField' => 'code',
            'externalIdPath' => 'id',
            'mapping' => [
                ['field' => 'name', 'path' => 'titulo'],
                ['field' => 'stock', 'path' => 'prioridad.codigo', 'valueMap' => ['1' => '10', '2' => '20']],
            ],
            'sinceParam' => 'desde',
            'pageParam' => 'pagina',
            'maxPages' => 3,
        ], JSON_THROW_ON_ERROR), $problems);
        self::assertSame([], $problems);

        $this->connectors->extraOperations[] = new ConnectorOperation('p1', 'c1', 'traer', 'Traer', 'pull', 'GET', '/tickets', [], [], [], [], 2, $config);

        $this->runner = new PullRunner(
            $this->pulls,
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
            new class implements SystemActorProviderInterface {
                public function actor(): UserContext
                {
                    return new UserContext('user-system', ['role-system'], [], UserType::Service);
                }
            },
            new class implements ScheduleCalculatorInterface {
                public function isValid(string $expression): bool
                {
                    return true;
                }

                public function nextRunAfter(string $expression, \DateTimeImmutable $from, string $timeZone): \DateTimeImmutable
                {
                    return $from->modify('+5 minutes');
                }
            },
            new class implements TimeZoneProviderInterface {
                public function timeZone(): string
                {
                    return 'UTC';
                }
            },
        );
    }

    private function answer(array $items): OutboundResponse
    {
        return new OutboundResponse(200, '', 5, null, null, json_encode(['data' => ['tickets' => $items]], JSON_THROW_ON_ERROR));
    }

    public function test_it_creates_new_items_and_translates_coded_values(): void
    {
        $this->caller->script = [$this->answer([['id' => 'T1', 'titulo' => 'Uno', 'prioridad' => ['codigo' => 2]]]), $this->answer([])];

        $reports = $this->runner->runDue($this->now);

        self::assertCount(1, $reports);
        self::assertSame(1, $reports[0]->created);
        $row = array_values($this->data->rows['Producto'])[0];
        self::assertSame('T1', $row['code']);
        self::assertSame('Uno', $row['name']);
        self::assertSame('20', $row['stock']);
        self::assertSame('user-system', $this->data->callsOf('create')[0]['actor']);
    }

    public function test_a_second_read_updates_instead_of_duplicating_and_skips_what_did_not_change(): void
    {
        $this->data->rows['Producto']['x1'] = ['id' => 'x1', 'code' => 'T1', 'name' => 'Viejo', 'stock' => '10'];
        $this->data->rows['Producto']['x2'] = ['id' => 'x2', 'code' => 'T2', 'name' => 'Igual', 'stock' => '10'];
        $this->caller->script = [$this->answer([
            ['id' => 'T1', 'titulo' => 'Nuevo', 'prioridad' => ['codigo' => 1]],
            ['id' => 'T2', 'titulo' => 'Igual', 'prioridad' => ['codigo' => 1]],
        ]), $this->answer([])];

        $report = $this->runner->runDue($this->now)[0];

        self::assertSame([0, 1, 1], [$report->created, $report->updated, $report->unchanged]);
        self::assertCount(2, $this->data->rows['Producto']);
        self::assertSame(['name' => 'Nuevo'], $this->data->callsOf('update')[0]['data']);
    }

    public function test_a_value_without_translation_is_a_warning_and_is_not_written(): void
    {
        $this->caller->script = [$this->answer([['id' => 'T1', 'titulo' => 'Uno', 'prioridad' => ['codigo' => 9]]]), $this->answer([])];

        $report = $this->runner->runDue($this->now)[0];

        self::assertSame(1, $report->created);
        self::assertSame(1, $report->warnings);
        self::assertArrayNotHasKey('stock', array_values($this->data->rows['Producto'])[0]);
        self::assertSame('partial', $report->status());
    }

    public function test_a_bad_item_is_counted_and_the_rest_still_saved(): void
    {
        $this->caller->script = [$this->answer([['titulo' => 'sin id'], ['id' => 'T2', 'titulo' => 'Dos']]), $this->answer([])];

        $report = $this->runner->runDue($this->now)[0];

        self::assertSame([1, 1], [$report->errors, $report->created]);
    }

    public function test_a_failed_read_changes_nothing_and_keeps_the_cursor(): void
    {
        $this->caller->script = [new OutboundResponse(503, '', 5)];

        $report = $this->runner->runDue($this->now)[0];

        self::assertSame('failed', $report->status());
        self::assertFalse($this->pulls->cursorMoved);
        self::assertSame([], $this->data->rows['Producto'] ?? []);
    }

    public function test_the_cursor_moves_after_a_good_read_and_is_sent_on_the_next(): void
    {
        $this->caller->script = [$this->answer([]), $this->answer([])];
        $this->runner->runDue($this->now);
        self::assertTrue($this->pulls->cursorMoved);
        self::assertSame('2026-01-01T10:00:00Z', $this->pulls->cursor);

        $this->pulls->makeDue();
        $this->caller->script = [$this->answer([])];
        $this->runner->runDue($this->now->modify('+5 minutes'));

        self::assertStringContainsString('desde=2026-01-01T10%3A00%3A00Z', $this->caller->sent[1]->url);
    }

    public function test_it_stops_at_the_page_limit_and_says_there_was_more(): void
    {
        $page = static fn (string $id): array => [['id' => $id, 'titulo' => $id]];
        $this->caller->script = [$this->answer($page('A')), $this->answer($page('B')), $this->answer($page('C'))];

        $report = $this->runner->runDue($this->now)[0];

        self::assertSame(3, $report->created);
        self::assertTrue($report->truncated);
        self::assertFalse($this->pulls->cursorMoved, 'what was left unread must be asked for again');
    }

    public function test_an_api_that_ignores_the_page_parameter_does_not_loop(): void
    {
        $same = $this->answer([['id' => 'A', 'titulo' => 'A']]);
        $this->caller->script = [$same, $same, $same];

        $report = $this->runner->runDue($this->now)[0];

        self::assertSame(1, $report->read);
        self::assertCount(2, $this->caller->sent);
    }

    public function test_the_same_moment_is_never_read_twice(): void
    {
        $this->caller->script = [$this->answer([]), $this->answer([])];

        $this->runner->runDue($this->now);
        $second = $this->runner->runDue($this->now);

        self::assertSame([], $second);
    }

    public function test_a_pull_config_is_checked_when_typed(): void
    {
        $problems = [];
        self::assertNull(PullConfig::fromJson('{"schedule":"* * * * *","entity":"X","externalIdField":"c","externalIdPath":"id","mapping":[{"field":"c","path":"a"}]}', $problems));
        self::assertNotEmpty($problems, 'the id field cannot be mapped too');

        $problems = [];
        self::assertNull(PullConfig::fromJson('no es json', $problems));
    }
}

final class MemoryPulls implements PullGatewayInterface
{
    public ?string $cursor = null;

    public bool $cursorMoved = false;

    /** @var array<string, string> */
    private array $next = [];

    private bool $running = false;

    public function ensureState(string $operationId): void
    {
        $this->next[$operationId] ??= '2000-01-01 00:00:00';
    }

    public function makeDue(): void
    {
        foreach ($this->next as $id => $_) {
            $this->next[$id] = '2000-01-01 00:00:00';
        }
    }

    public function findDue(): array
    {
        $due = [];
        foreach ($this->next as $id => $at) {
            if ($at <= '2026-01-01 10:00:00' || str_starts_with($at, '2000')) {
                $due[] = ['operationId' => $id, 'nextRunAt' => $at, 'cursor' => $this->cursor];
            }
        }

        return $due;
    }

    public function findOne(string $operationId): ?array
    {
        return isset($this->next[$operationId]) ? ['operationId' => $operationId, 'nextRunAt' => $this->next[$operationId], 'cursor' => $this->cursor] : null;
    }

    public function claim(string $operationId, string $expectedNextRunAt, string $newNextRunAt): bool
    {
        if (($this->next[$operationId] ?? null) !== $expectedNextRunAt) {
            return false;
        }
        $this->next[$operationId] = $newNextRunAt;

        return true;
    }

    public function finish(string $operationId, ?string $cursor, bool $moveCursor): void
    {
        if ($moveCursor) {
            $this->cursor = $cursor;
            $this->cursorMoved = true;
        }
    }

    public function recordRun(PullReport $report): void
    {
    }

    public function overview(int $runsPerOperation): array
    {
        return [];
    }
}
