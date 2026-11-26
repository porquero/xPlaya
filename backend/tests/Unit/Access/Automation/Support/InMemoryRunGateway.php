<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation\Support;

use Xplaya\Core\Access\Contract\AutomationRunGatewayInterface;

/** The run log held in an array, with the same uniqueness rule as the real table: one run per (rule, record, trigger key). */
final class InMemoryRunGateway implements AutomationRunGatewayInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $runs = [];

    public function claim(string $id, string $ruleId, string $ruleName, string $entityName, string $recordId, string $event, string $executionMode, string $triggerKey, ?string $snapshot = null): bool
    {
        foreach ($this->runs as $run) {
            if ($run['ruleId'] === $ruleId && $run['recordId'] === $recordId && $run['triggerKey'] === $triggerKey) {
                return false;
            }
        }

        $this->runs[$id] = [
            'id' => $id,
            'ruleId' => $ruleId,
            'ruleName' => $ruleName,
            'entityName' => $entityName,
            'recordId' => $recordId,
            'event' => $event,
            'executionMode' => $executionMode,
            'triggerKey' => $triggerKey,
            'status' => 'running',
            'currentStep' => 0,
            'errorMessage' => null,
            'startedAt' => '2026-01-01 00:00:00',
            'finishedAt' => null,
            'snapshot' => $snapshot,
        ];

        return true;
    }

    public function markStep(string $id, int $step): void
    {
        $this->runs[$id]['currentStep'] = $step;
    }

    public function markDone(string $id): void
    {
        $this->runs[$id]['status'] = 'done';
    }

    public function reopen(string $id): bool
    {
        if (($this->runs[$id]['status'] ?? null) !== 'failed') {
            return false;
        }

        $this->runs[$id]['status'] = 'running';
        $this->runs[$id]['errorMessage'] = null;

        return true;
    }

    public function markFailed(string $id, int $step, string $message): void
    {
        $this->runs[$id]['status'] = 'failed';
        $this->runs[$id]['currentStep'] = $step;
        $this->runs[$id]['errorMessage'] = $message;
    }

    public function find(string $id): ?array
    {
        return $this->runs[$id] ?? null;
    }

    public function findRecent(int $limit = 50, ?string $status = null): array
    {
        return array_values(array_filter($this->runs, static fn (array $r): bool => $status === null || $r['status'] === $status));
    }

    /** @return array<int, array<string, mixed>> */
    public function withStatus(string $status): array
    {
        return $this->findRecent(500, $status);
    }
}
