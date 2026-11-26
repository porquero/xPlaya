<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation\Support;

use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;

/** Automation rules held in an array, with the same selection and ordering rules as the real gateway. */
final class InMemoryRuleGateway implements AutomationRuleGatewayInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $rules = [];

    private int $counter = 0;

    /**
     * Adds a rule with sensible defaults; a test only states what it cares about.
     *
     * @param array<string, mixed> $overrides
     */
    public function add(array $overrides): string
    {
        $id = $overrides['id'] ?? 'rule-' . (++$this->counter);

        $this->rules[$id] = $overrides + [
            'id' => $id,
            'name' => "Regla {$id}",
            'entityName' => 'Venta',
            'event' => 'afterUpdate',
            'executionMode' => 'atomic',
            'isActive' => true,
            'conditions' => [],
            'actions' => [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'tocada']]]],
            'origin' => 'manual',
            'sortOrder' => 0,
            'createdAt' => '2026-01-01 00:00:00',
            'modifiedAt' => '2026-01-01 00:00:00',
        ];

        return $id;
    }

    public function insert(string $id, string $name, string $entityName, string $event, string $executionMode, bool $isActive, array $conditions, array $actions, string $origin, int $sortOrder): void
    {
        $this->add(compact('id', 'name', 'entityName', 'event', 'executionMode', 'isActive', 'conditions', 'actions', 'origin', 'sortOrder'));
    }

    public function update(string $id, string $name, string $event, string $executionMode, bool $isActive, array $conditions, array $actions, int $sortOrder): void
    {
        $this->rules[$id] = compact('name', 'event', 'executionMode', 'isActive', 'conditions', 'actions', 'sortOrder') + $this->rules[$id];
    }

    public function setActive(string $id, bool $isActive): void
    {
        $this->rules[$id]['isActive'] = $isActive;
    }

    public function delete(string $id): void
    {
        unset($this->rules[$id]);
    }

    public function find(string $id): ?array
    {
        return $this->rules[$id] ?? null;
    }

    public function findAll(): array
    {
        return array_values($this->rules);
    }

    public function findActive(string $entityName, array $events): array
    {
        $found = array_values(array_filter(
            $this->rules,
            static fn (array $r): bool => $r['isActive'] && $r['entityName'] === $entityName && in_array($r['event'], $events, true),
        ));

        // Stable: PHP's sort keeps insertion order for equal keys.
        usort($found, static fn (array $a, array $b): int => $a['sortOrder'] <=> $b['sortOrder']);

        return $found;
    }
}
