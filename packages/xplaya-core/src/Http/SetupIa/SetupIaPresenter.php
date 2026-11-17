<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\SetupIa;

use Xplaya\Core\Admin\SetupIa\PlanIssue;
use Xplaya\Core\Admin\SetupIa\PlanRun;

/** Arma los arreglos que la pantalla Setup IA recibe como JSON. */
final class SetupIaPresenter
{
    /**
     * @return array{summary: string, operations: array<int, array<string, string>>, done: int, total: int, finished: bool, failedId: ?string}
     */
    public function state(PlanRun $run): array
    {
        $operations = [];
        foreach ($run->plan->operations as $op) {
            $operations[] = [
                'id' => $op->id,
                'op' => $op->op,
                'motivo' => $op->motivo,
                'status' => $run->statusOf($op->id),
                'message' => $run->resultOf($op->id)?->message ?? '',
            ];
        }

        return [
            'summary' => $run->plan->summary,
            'operations' => $operations,
            'done' => $run->doneCount(),
            'total' => count($run->plan->operations),
            'finished' => $run->isFinished(),
            'failedId' => $run->failure()?->operationId,
        ];
    }

    /**
     * @param array<int, PlanIssue> $issues
     * @return array<int, array{operationId: ?string, code: string, message: string}>
     */
    public function issues(array $issues): array
    {
        return array_map(static fn (PlanIssue $i): array => $i->toArray(), $issues);
    }
}
