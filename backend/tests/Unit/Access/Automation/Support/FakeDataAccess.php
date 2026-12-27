<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation\Support;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\NumericAdjusterInterface;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\Query\ResultCollection;
use Xplaya\Core\Access\UserContext;

/**
 * An in-memory stand-in for DataAccess, with just enough behavior for the
 * automation engine: records by entity and id, relations declared by hand, a
 * log of every write, and a way to make a chosen write fail.
 *
 * It performs no permission checks - those are DataAccess's job and have their
 * own tests. What matters here is WHAT the engine asks it to do, and in what
 * order.
 */
final class FakeDataAccess implements DataAccessInterface, NumericAdjusterInterface
{
    /** @var array<string, array<string, array<string, mixed>>> entity => id => fields */
    public array $rows = [];

    /** @var array<string, array{0: string, 1: array<int, string>}> "Entity#id#relation" => [target entity, ids] */
    public array $related = [];

    /** @var array<int, array<string, mixed>> Every write, in order: op, entity, id, plus data/field/delta. */
    public array $calls = [];

    /** @var array<string, string> "op:Entity" or "op:Entity#id" => message of the failure to raise. */
    public array $failOn = [];

    /** Called on every write, before it takes effect - lets a test act as a hook would. */
    public ?\Closure $onWrite = null;

    /** @var array<int, array<string, mixed>> */
    public array $relateCalls = [];

    private int $counter = 0;

    public function relateTo(string $entity, string $id, string $relation, string $targetEntity, string ...$targetIds): void
    {
        $this->related["{$entity}#{$id}#{$relation}"] = [$targetEntity, array_values($targetIds)];
    }

    /** @return array<int, array<string, mixed>> */
    public function callsOf(string $op): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c['op'] === $op));
    }

    public function create(string $entityType, array $data, UserContext $actor): string
    {
        $this->beforeWrite('create', $entityType, null);

        $id = 'new-' . (++$this->counter);
        $this->rows[$entityType][$id] = $data + ['id' => $id];
        $this->calls[] = ['op' => 'create', 'entity' => $entityType, 'id' => $id, 'data' => $data, 'actor' => $actor->userId];

        return $id;
    }

    public function answerAction(string $entityType, string $id, array $changes, UserContext $actor): void
    {
        $this->update($entityType, $id, $changes, $actor);
    }

    public function update(string $entityType, string $id, array $changes, UserContext $actor): void
    {
        $this->beforeWrite('update', $entityType, $id);

        if (!isset($this->rows[$entityType][$id])) {
            throw new \RuntimeException("{$entityType}#{$id} not found");
        }

        $this->rows[$entityType][$id] = $changes + $this->rows[$entityType][$id];
        $this->calls[] = ['op' => 'update', 'entity' => $entityType, 'id' => $id, 'data' => $changes, 'actor' => $actor->userId];
    }

    public function adjustNumeric(string $entityType, string $id, string $field, string $delta, UserContext $actor): void
    {
        $this->beforeWrite('adjust', $entityType, $id);

        if (!isset($this->rows[$entityType][$id])) {
            throw new \RuntimeException("{$entityType}#{$id} not found");
        }

        $this->rows[$entityType][$id][$field] = (float) ($this->rows[$entityType][$id][$field] ?? 0) + (float) $delta;
        $this->calls[] = ['op' => 'adjust', 'entity' => $entityType, 'id' => $id, 'field' => $field, 'delta' => $delta, 'actor' => $actor->userId];
    }

    public function find(string $entityType, string $id, UserContext $actor): ?array
    {
        return isset($this->rows[$entityType][$id]) ? $this->rows[$entityType][$id] + ['id' => $id] : null;
    }

    public function relate(string $sourceEntityType, string $sourceId, string $relationName, QueryCriteria $criteria, UserContext $actor): ResultCollection
    {
        $this->relateCalls[] = ['entity' => $sourceEntityType, 'id' => $sourceId, 'relation' => $relationName, 'limit' => $criteria->limit, 'offset' => $criteria->offset];

        [$target, $ids] = $this->related["{$sourceEntityType}#{$sourceId}#{$relationName}"] ?? [null, []];

        $rows = [];
        foreach (array_slice($ids, $criteria->offset, $criteria->limit) as $id) {
            $rows[] = ($this->rows[(string) $target][$id] ?? []) + ['id' => $id];
        }

        return new ResultCollection($rows, count($ids));
    }

    private function beforeWrite(string $op, string $entity, ?string $id): void
    {
        foreach ([$id !== null ? "{$op}:{$entity}#{$id}" : null, "{$op}:{$entity}"] as $key) {
            if ($key !== null && isset($this->failOn[$key])) {
                throw new \RuntimeException($this->failOn[$key]);
            }
        }

        if ($this->onWrite !== null) {
            ($this->onWrite)();
        }
    }

    public function aggregate(string $entityType, \Xplaya\Core\Access\Query\AggregateCriteria $criteria, UserContext $actor): \Xplaya\Core\Access\Query\AggregateResult
    {
        throw new \LogicException('FakeDataAccess does not aggregate.');
    }

    public function listBehind(string $entityType, \Xplaya\Core\Access\Query\AggregateCriteria $criteria, int $limit, int $offset, UserContext $actor): ResultCollection
    {
        throw new \LogicException('FakeDataAccess does not list behind an aggregate.');
    }

    public function list(string $entityType, QueryCriteria $criteria, UserContext $actor): ResultCollection
    {
        $matches = [];
        foreach ($this->rows[$entityType] ?? [] as $row) {
            foreach ($criteria->filters as $field => $value) {
                if (($row[$field] ?? null) !== $value) {
                    continue 2;
                }
            }
            $matches[] = $row;
        }

        // Newest first, like the real list() does when the entity has createdAt.
        $matches = array_reverse($matches);

        return new ResultCollection(array_slice($matches, $criteria->offset, $criteria->limit), count($matches));
    }

    public function editableFieldNames(string $entityType, string $id, UserContext $actor): array
    {
        throw new \LogicException('not used by the engine');
    }

    public function evaluatedDefaults(string $entityType, UserContext $actor): array
    {
        return [];
    }

    public function readableFieldNames(string $entityType, UserContext $actor): array
    {
        throw new \LogicException('not used by the engine');
    }

    public function creatableFieldNames(string $entityType, UserContext $actor): array
    {
        throw new \LogicException('not used by the engine');
    }

    public function neighbours(string $entityType, string $id, UserContext $actor): array
    {
        throw new \LogicException('not used by the engine');
    }

    public function canReadAny(string $entityType, UserContext $actor): bool
    {
        throw new \LogicException('not used by the engine');
    }

    public function canEditAny(string $entityType, UserContext $actor): bool
    {
        throw new \LogicException('not used by the engine');
    }

    public function canDeleteAny(string $entityType, UserContext $actor): bool
    {
        throw new \LogicException('not used by the engine');
    }

    public function delete(string $entityType, string $id, UserContext $actor): void
    {
        throw new \LogicException('not used by the engine');
    }

    public function isDeletable(string $entityType, string $id, UserContext $actor): bool
    {
        throw new \LogicException('not used by the engine');
    }

    public function searchLabel(
        string $entityType,
        string $term,
        UserContext $actor,
        int $limit = 20,
        ?string $excludeRelatedToType = null,
        ?string $excludeRelatedToId = null,
        bool $onlyUnassignedTo = false,
        ?string $forEntityType = null,
        ?string $forRelation = null,
    ): ResultCollection {
        throw new \LogicException('not used by the engine');
    }

    public function attachManyToMany(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        throw new \LogicException('not used by the engine');
    }

    public function detachManyToMany(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        throw new \LogicException('not used by the engine');
    }

    public function attachByForeignKey(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        throw new \LogicException('not used by the engine');
    }

    public function detachByForeignKey(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        throw new \LogicException('not used by the engine');
    }

    public function lockedRelations(string $entityType, string $id, UserContext $actor): array
    {
        return [];
    }

    public function assertRelationUnlocked(string $entityType, string $id, string $relationName, UserContext $actor): void
    {
    }

    /** @var array<string, bool> "Entity#id" => locked */
    public array $locks = [];

    public function isLocked(string $entityType, string $id, UserContext $actor): bool
    {
        return $this->locks[$entityType . '#' . $id] ?? false;
    }

    public function lockedIds(string $entityType, array $ids): array
    {
        return array_values(array_filter($ids, fn (string $id): bool => $this->locks[$entityType . '#' . $id] ?? false));
    }

    public function setLocked(string $entityType, string $id, bool $locked, UserContext $actor): void
    {
        $this->locks[$entityType . '#' . $id] = $locked;
    }
}
