<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Persistence of automation rules: for one entity and one event, which
 * conditions are evaluated and which actions run.
 *
 * This gateway stores and returns rules as they are. It validates nothing:
 * the shape of "conditions" and "actions", the allowed events, modes and
 * origins are the business of whoever writes (AutomationAdministrator) and
 * whoever executes (the automation engine).
 *
 * Rule shape in every method that returns one:
 *
 *   id, name, entityName, event, executionMode ('atomic'|'eventual'),
 *   isActive, conditions (decoded JSON), actions (decoded JSON),
 *   origin ('manual'|'setupIa'), sortOrder, createdAt, modifiedAt
 *
 * @phpstan-type Rule array{id: string, name: string, entityName: string, event: string, executionMode: string, isActive: bool, conditions: array<mixed>, actions: array<mixed>, origin: string, sortOrder: int, createdAt: string, modifiedAt: string}
 */
interface AutomationRuleGatewayInterface
{
    /**
     * @param array<mixed> $conditions
     * @param array<mixed> $actions
     */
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
    ): void;

    /**
     * The target entity and the origin never change once a rule exists: a
     * rule's conditions and actions refer to the fields of its entity, so
     * pointing it at another one means writing a new rule.
     *
     * @param array<mixed> $conditions
     * @param array<mixed> $actions
     */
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
    ): void;

    public function setActive(string $id, bool $isActive): void;

    /** Soft delete (deleted = 1), never a DELETE. */
    public function delete(string $id): void;

    /** @return Rule|null null if it does not exist or was deleted */
    public function find(string $id): ?array;

    /**
     * Every non-deleted rule, grouped by entity and event, in execution order.
     *
     * @return array<int, Rule>
     */
    public function findAll(): array;

    /**
     * The active rules to run for one entity and a set of events, in
     * execution order (sortOrder, then creation). The caller passes every
     * event that applies to what just happened: a creation asks for
     * ['afterCreate', 'afterCreateOrUpdate'].
     *
     * @param array<int, string> $events
     * @return array<int, Rule>
     */
    public function findActive(string $entityName, array $events): array;

    /**
     * The active scheduled rules whose next run is due at $now (a
     * 'Y-m-d H:i:s' moment), oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findDueScheduled(string $now): array;

    /**
     * Moves a scheduled rule on to its next run, but only if nobody else did
     * it first: true when this caller won the claim.
     */
    public function claimScheduledRun(string $id, ?string $expectedNextRunAt, string $lastRunAt, ?string $nextRunAt): bool;
}
