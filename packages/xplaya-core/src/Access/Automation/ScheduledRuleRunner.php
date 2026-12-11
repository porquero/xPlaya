<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

use Xplaya\Core\Access\Contract\AutomationEngineInterface;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\ScheduleCalculatorInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Contract\TimeZoneProviderInterface;
use Xplaya\Core\Access\Query\QueryCriteria;

/**
 * Runs the scheduled rules that are due. Each is moved on to its next moment
 * first, with a claim only one caller can win, so two overlapping ticks never
 * run the same rule for the same moment. It then looks at the records of the
 * rule's entity, as the system actor, and hands each to the engine, which
 * checks the conditions and, through the run log, never repeats what the
 * repeat policy forbids.
 */
final class ScheduledRuleRunner
{
    public const BATCH = 500;

    /** Records looked at per rule per run; a rule that finds more says so. */
    public const MAX_RECORDS = 5000;

    public function __construct(
        private readonly AutomationRuleGatewayInterface $rules,
        private readonly AutomationEngineInterface $engine,
        private readonly DataAccessInterface $dataAccess,
        private readonly SystemActorProviderInterface $systemActor,
        private readonly ScheduleCalculatorInterface $schedules,
        private readonly TimeZoneProviderInterface $zone,
    ) {
    }

    /**
     * @return array<int, array{ruleId: string, name: string, scanned: int, done: int, skipped: int, failed: int, truncated: bool}>
     */
    public function runDue(\DateTimeImmutable $now): array
    {
        $utc = new \DateTimeZone('UTC');
        $nowText = $now->setTimezone($utc)->format('Y-m-d H:i:s');

        $reports = [];
        foreach ($this->rules->findDueScheduled($nowText) as $row) {
            $next = $this->schedules->nextRunAfter((string) $row['schedule'], $now, $this->zone->timeZone());
            $claimed = $this->rules->claimScheduledRun(
                (string) $row['id'],
                $row['nextRunAt'],
                $nowText,
                $next->setTimezone($utc)->format('Y-m-d H:i:s'),
            );
            if ($claimed) {
                $reports[] = $this->process($row, 'slot:' . $row['nextRunAt'], $now);
            }
        }

        return $reports;
    }

    /**
     * One rule right now, whatever its timetable says (the "run now" button).
     *
     * @return array{ruleId: string, name: string, scanned: int, done: int, skipped: int, failed: int, truncated: bool}
     */
    public function runNow(string $ruleId, \DateTimeImmutable $now): array
    {
        $row = $this->rules->find($ruleId);
        if ($row === null || $row['event'] !== 'scheduled') {
            throw new \InvalidArgumentException('La regla no existe o no es una regla programada.');
        }

        return $this->process($row, 'manual:' . $now->format('YmdHis'), $now);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{ruleId: string, name: string, scanned: int, done: int, skipped: int, failed: int, truncated: bool}
     */
    private function process(array $row, string $slot, \DateTimeImmutable $now): array
    {
        $policy = (string) ($row['repeatPolicy'] ?? 'once');
        $triggerKey = match ($policy) {
            'each_run' => $slot,
            'daily' => 'day:' . $now->setTimezone(new \DateTimeZone($this->zone->timeZone()))->format('Y-m-d'),
            default => 'once',
        };

        $actor = $this->systemActor->actor();
        $report = ['ruleId' => (string) $row['id'], 'name' => (string) $row['name'], 'scanned' => 0, 'done' => 0, 'skipped' => 0, 'failed' => 0, 'truncated' => false];

        for ($offset = 0; $offset < self::MAX_RECORDS; $offset += self::BATCH) {
            $page = $this->dataAccess->list((string) $row['entityName'], new QueryCriteria(orderBy: ['id' => 'asc'], limit: self::BATCH, offset: $offset), $actor);

            foreach ($page->rows as $record) {
                ++$report['scanned'];
                $change = new RecordChange((string) $row['entityName'], (string) $record['id'], ChangeKind::Scheduled, $record, $record, 'sched:' . $triggerKey);
                $result = $this->engine->runScheduled((string) $row['id'], $change);
                match ($result->status) {
                    RuleResult::DONE => ++$report['done'],
                    RuleResult::FAILED => ++$report['failed'],
                    default => ++$report['skipped'],
                };
            }

            if (count($page->rows) < self::BATCH) {
                return $report;
            }
        }

        $report['truncated'] = true;

        return $report;
    }
}
