<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over xplaya_automation_rule: a small fixed-shape table with no row
 * ACL, read by the automation engine and written only through
 * AutomationAdministrator. It uses the same PDO handle as DbalEntityGateway,
 * so what it writes takes part in the transaction of the save that is running.
 */
final class PdoAutomationRuleGateway implements AutomationRuleGatewayInterface
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    private const COLUMNS = 'id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order, schedule, repeat_policy, next_run_at, last_run_at, created_at, modified_at';

    private const ORDER = 'sort_order ASC, created_at ASC, id ASC';

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function insert(
        string $id,
        string $name,
        string $entityName,
        string $event,
        string $executionMode,
        bool $isActive,
        array $conditions,
        array $actions,
        string $origin,
        int $sortOrder,
        ?string $schedule = null,
        string $repeatPolicy = 'once',
        ?string $nextRunAt = null,
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->table()}
                (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order, schedule, repeat_policy, next_run_at, created_at, modified_at, deleted)
             VALUES (:id, :name, :entityName, :event, :executionMode, :isActive, :conditions, :actions, :origin, :sortOrder, :schedule, :repeatPolicy, :nextRunAt, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $id,
            'name' => $name,
            'entityName' => $entityName,
            'event' => $event,
            'executionMode' => $executionMode,
            'isActive' => (int) $isActive,
            'conditions' => json_encode($conditions, self::JSON_FLAGS),
            'actions' => json_encode($actions, self::JSON_FLAGS),
            'origin' => $origin,
            'sortOrder' => $sortOrder,
            'schedule' => $schedule,
            'repeatPolicy' => $repeatPolicy,
            'nextRunAt' => $nextRunAt,
        ]);
    }

    public function update(
        string $id,
        string $name,
        string $event,
        string $executionMode,
        bool $isActive,
        array $conditions,
        array $actions,
        int $sortOrder,
        ?string $schedule = null,
        string $repeatPolicy = 'once',
        ?string $nextRunAt = null,
    ): void {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()}
             SET name = :name, event = :event, execution_mode = :executionMode, is_active = :isActive,
                 conditions = :conditions, actions = :actions, sort_order = :sortOrder,
                 schedule = :schedule, repeat_policy = :repeatPolicy, next_run_at = :nextRunAt, modified_at = NOW()
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute([
            'id' => $id,
            'name' => $name,
            'event' => $event,
            'executionMode' => $executionMode,
            'isActive' => (int) $isActive,
            'conditions' => json_encode($conditions, self::JSON_FLAGS),
            'actions' => json_encode($actions, self::JSON_FLAGS),
            'sortOrder' => $sortOrder,
            'schedule' => $schedule,
            'repeatPolicy' => $repeatPolicy,
            'nextRunAt' => $nextRunAt,
        ]);
    }

    public function setActive(string $id, bool $isActive): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()} SET is_active = :isActive, modified_at = NOW() WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $id, 'isActive' => (int) $isActive]);
    }

    public function delete(string $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()} SET deleted = 1, modified_at = NOW() WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);
    }

    public function find(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            'SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE deleted = 0 ORDER BY entity_name ASC, event ASC, " . self::ORDER
        );

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findActive(string $entityName, array $events): array
    {
        if ($events === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($events), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . " FROM {$this->table()}
             WHERE deleted = 0 AND is_active = 1 AND entity_name = ? AND event IN ({$placeholders})
             ORDER BY " . self::ORDER
        );
        $stmt->execute([$entityName, ...array_values($events)]);

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findDueScheduled(string $now): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . " FROM {$this->table()}
             WHERE deleted = 0 AND is_active = 1 AND event = 'scheduled' AND next_run_at IS NOT NULL AND next_run_at <= :now
             ORDER BY next_run_at ASC, id ASC"
        );
        $stmt->execute(['now' => $now]);

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function claimScheduledRun(string $id, ?string $expectedNextRunAt, string $lastRunAt, ?string $nextRunAt): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()} SET last_run_at = :last, next_run_at = :next
             WHERE id = :id AND deleted = 0 AND next_run_at <=> :expected"
        );
        $stmt->execute(['id' => $id, 'last' => $lastRunAt, 'next' => $nextRunAt, 'expected' => $expectedNextRunAt]);

        return $stmt->rowCount() === 1;
    }

    private function table(): string
    {
        return $this->naming->physical('automation_rule');
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, name: string, entityName: string, event: string, executionMode: string, isActive: bool, conditions: array<mixed>, actions: array<mixed>, origin: string, sortOrder: int, createdAt: string, modifiedAt: string}
     */
    private function hydrate(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'entityName' => (string) $row['entity_name'],
            'event' => (string) $row['event'],
            'executionMode' => (string) $row['execution_mode'],
            'isActive' => (bool) $row['is_active'],
            'conditions' => $this->decode((string) $row['conditions']),
            'actions' => $this->decode((string) $row['actions']),
            'origin' => (string) $row['origin'],
            'sortOrder' => (int) $row['sort_order'],
            'schedule' => $row['schedule'] === null ? null : (string) $row['schedule'],
            'repeatPolicy' => (string) $row['repeat_policy'],
            'nextRunAt' => $row['next_run_at'] === null ? null : (string) $row['next_run_at'],
            'lastRunAt' => $row['last_run_at'] === null ? null : (string) $row['last_run_at'],
            'createdAt' => (string) $row['created_at'],
            'modifiedAt' => (string) $row['modified_at'],
        ];
    }

    /** @return array<mixed> */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
