<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use PDOException;
use Xplaya\Core\Access\Contract\AutomationRunGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over xplaya_automation_run. It uses the same PDO handle as
 * DbalEntityGateway, so a claim made while a save is in flight takes part in
 * that save's transaction: it is confirmed with it and rolled back with it.
 */
final class PdoAutomationRunGateway implements AutomationRunGatewayInterface
{
    private const COLUMNS = 'id, rule_id, rule_name, entity_name, record_id, event, execution_mode, trigger_key, status, current_step, error_message, started_at, finished_at, change_snapshot';

    /** MariaDB/MySQL error code for a duplicate key. */
    private const DUPLICATE_KEY_CODE = 1062;

    private const TRIGGER_KEY_NAME = 'uq_automation_run_trigger';

    private const MAX_ERROR_LENGTH = 1000;

    private const MAX_PAGE = 500;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function claim(
        string $id,
        string $ruleId,
        string $ruleName,
        string $entityName,
        string $recordId,
        string $event,
        string $executionMode,
        string $triggerKey,
        ?string $snapshot = null,
    ): bool {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->table()}
                (id, rule_id, rule_name, entity_name, record_id, event, execution_mode, trigger_key, status, current_step, change_snapshot, started_at, deleted)
             VALUES (:id, :ruleId, :ruleName, :entityName, :recordId, :event, :executionMode, :triggerKey, 'running', 0, :snapshot, NOW(), 0)"
        );

        try {
            $stmt->execute([
                'id' => $id,
                'ruleId' => $ruleId,
                'ruleName' => $ruleName,
                'entityName' => $entityName,
                'recordId' => $recordId,
                'event' => $event,
                'executionMode' => $executionMode,
                'triggerKey' => $triggerKey,
                'snapshot' => $snapshot,
            ]);
        } catch (PDOException $e) {
            // Only a clash on the trigger key means "already claimed". A clash
            // on the primary key or any other error is a real failure and must
            // not be read as "someone else owns this run".
            if ((int) ($e->errorInfo[1] ?? 0) === self::DUPLICATE_KEY_CODE
                && str_contains((string) ($e->errorInfo[2] ?? ''), self::TRIGGER_KEY_NAME)) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    public function markStep(string $id, int $step): void
    {
        $stmt = $this->pdo->prepare("UPDATE {$this->table()} SET current_step = :step WHERE id = :id");
        $stmt->execute(['id' => $id, 'step' => $step]);
    }

    public function markDone(string $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE {$this->table()} SET status = 'done', finished_at = NOW() WHERE id = :id");
        $stmt->execute(['id' => $id]);
    }

    public function reopen(string $id): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()}
             SET status = 'running', error_message = NULL, finished_at = NULL
             WHERE id = :id AND status = 'failed' AND deleted = 0"
        );
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() === 1;
    }

    public function markFailed(string $id, int $step, string $message): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()}
             SET status = 'failed', current_step = :step, error_message = :message, finished_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'step' => $step,
            'message' => mb_substr($message, 0, self::MAX_ERROR_LENGTH),
        ]);
    }

    public function find(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findRecent(int $limit = 50, ?string $status = null): array
    {
        // The limit is cast and clamped, then written into the statement:
        // LIMIT does not take a bound parameter reliably across drivers.
        $limit = max(1, min(self::MAX_PAGE, $limit));

        $sql = 'SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE deleted = 0";
        $params = [];
        if ($status !== null) {
            $sql .= ' AND status = :status';
            $params['status'] = $status;
        }
        $sql .= " ORDER BY started_at DESC, id DESC LIMIT {$limit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function table(): string
    {
        return $this->naming->physical('automation_run');
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, ruleId: string, ruleName: string, entityName: string, recordId: string, event: string, executionMode: string, triggerKey: string, status: string, currentStep: int, errorMessage: ?string, startedAt: string, finishedAt: ?string, snapshot: ?string}
     */
    private function hydrate(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'ruleId' => (string) $row['rule_id'],
            'ruleName' => (string) $row['rule_name'],
            'entityName' => (string) $row['entity_name'],
            'recordId' => (string) $row['record_id'],
            'event' => (string) $row['event'],
            'executionMode' => (string) $row['execution_mode'],
            'triggerKey' => (string) $row['trigger_key'],
            'status' => (string) $row['status'],
            'currentStep' => (int) $row['current_step'],
            'errorMessage' => $row['error_message'] !== null ? (string) $row['error_message'] : null,
            'startedAt' => (string) $row['started_at'],
            'finishedAt' => $row['finished_at'] !== null ? (string) $row['finished_at'] : null,
            'snapshot' => $row['change_snapshot'] !== null ? (string) $row['change_snapshot'] : null,
        ];
    }
}
