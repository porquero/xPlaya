<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Connector\PullReport;
use Xplaya\Core\Access\Contract\PullGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over the two tables of the scheduled reads. A run being read is
 * marked for at most RUN_LOCK_MINUTES, so a process that dies never leaves an
 * operation stuck.
 */
final class PdoPullGateway implements PullGatewayInterface
{
    private const RUN_LOCK_MINUTES = 15;

    /** Runs kept in the history per operation; older ones are marked deleted. */
    private const KEEP_RUNS = 100;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function ensureState(string $operationId): void
    {
        $this->pdo->prepare("INSERT IGNORE INTO {$this->state()} (operation_id, next_run_at) VALUES (:id, NOW())")->execute(['id' => $operationId]);
    }

    public function findDue(): array
    {
        $stmt = $this->pdo->query(
            "SELECT operation_id, DATE_FORMAT(next_run_at, '%Y-%m-%d %H:%i:%s') AS next_run_at, cursor_value FROM {$this->state()}
             WHERE next_run_at <= NOW() AND (running_until IS NULL OR running_until < NOW()) ORDER BY next_run_at ASC"
        );

        return array_map(static fn (array $r): array => ['operationId' => (string) $r['operation_id'], 'nextRunAt' => (string) $r['next_run_at'], 'cursor' => $r['cursor_value'] !== null ? (string) $r['cursor_value'] : null], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findOne(string $operationId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT operation_id, DATE_FORMAT(next_run_at, '%Y-%m-%d %H:%i:%s') AS next_run_at, cursor_value FROM {$this->state()}
             WHERE operation_id = :id AND (running_until IS NULL OR running_until < NOW())"
        );
        $stmt->execute(['id' => $operationId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);

        return $r === false ? null : ['operationId' => (string) $r['operation_id'], 'nextRunAt' => (string) $r['next_run_at'], 'cursor' => $r['cursor_value'] !== null ? (string) $r['cursor_value'] : null];
    }

    public function claim(string $operationId, string $expectedNextRunAt, string $newNextRunAt): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->state()} SET next_run_at = :next, running_until = DATE_ADD(NOW(), INTERVAL " . self::RUN_LOCK_MINUTES . " MINUTE)
             WHERE operation_id = :id AND next_run_at = :expected AND (running_until IS NULL OR running_until < NOW())"
        );
        $stmt->execute(['next' => $newNextRunAt, 'id' => $operationId, 'expected' => $expectedNextRunAt]);

        return $stmt->rowCount() === 1;
    }

    public function finish(string $operationId, ?string $cursor, bool $moveCursor): void
    {
        $sql = "UPDATE {$this->state()} SET running_until = NULL, last_run_at = NOW()" . ($moveCursor ? ', cursor_value = :cursor' : '') . ' WHERE operation_id = :id';
        $params = ['id' => $operationId] + ($moveCursor ? ['cursor' => $cursor] : []);
        $this->pdo->prepare($sql)->execute($params);
    }

    public function recordRun(PullReport $r): void
    {
        $this->pdo->prepare(
            "INSERT INTO {$this->runs()}
                (operation_id, run_trigger, status, items_read, created_count, updated_count, unchanged_count, warnings, errors, truncated, error_message, duration_ms, created_at, deleted)
             VALUES (:op, :trigger, :status, :read, :created, :updated, :unchanged, :warnings, :errors, :truncated, :message, :duration, NOW(), 0)"
        )->execute([
            'op' => $r->operationId,
            'trigger' => $r->trigger,
            'status' => $r->status(),
            'read' => $r->read,
            'created' => $r->created,
            'updated' => $r->updated,
            'unchanged' => $r->unchanged,
            'warnings' => $r->warnings,
            'errors' => $r->errors,
            'truncated' => $r->truncated ? 1 : 0,
            'message' => $r->error ?? $r->firstProblem,
            'duration' => $r->durationMs,
        ]);

        // History is bounded: everything older than the latest runs is hidden, never deleted.
        $this->pdo->prepare(
            "UPDATE {$this->runs()} SET deleted = 1
             WHERE operation_id = :op AND deleted = 0 AND id < COALESCE(
                (SELECT m.id FROM (SELECT id FROM {$this->runs()} WHERE operation_id = :op2 AND deleted = 0 ORDER BY id DESC LIMIT 1 OFFSET " . (self::KEEP_RUNS - 1) . ') m), 0)'
        )->execute(['op' => $r->operationId, 'op2' => $r->operationId]);
    }

    public function overview(int $runsPerOperation): array
    {
        $out = [];
        $states = $this->pdo->query(
            "SELECT operation_id, DATE_FORMAT(next_run_at, '%Y-%m-%d %H:%i:%s') AS next_run_at, cursor_value, (running_until IS NOT NULL AND running_until >= NOW()) AS running FROM {$this->state()}"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($states as $s) {
            $out[(string) $s['operation_id']] = ['nextRunAt' => (string) $s['next_run_at'], 'cursor' => $s['cursor_value'] !== null ? (string) $s['cursor_value'] : null, 'running' => (bool) $s['running'], 'runs' => []];
        }

        $runs = $this->pdo->query("SELECT * FROM {$this->runs()} WHERE deleted = 0 ORDER BY id DESC LIMIT 2000")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($runs as $run) {
            $op = (string) $run['operation_id'];
            if (isset($out[$op]) && count($out[$op]['runs']) < $runsPerOperation) {
                $out[$op]['runs'][] = $run;
            }
        }

        return $out;
    }

    private function state(): string
    {
        return $this->naming->physical('connector_pull_state');
    }

    private function runs(): string
    {
        return $this->naming->physical('connector_pull_run');
    }
}
