<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Automation\AutomationRule;
use Xplaya\Core\Access\Automation\AutomationRuleParser;
use Xplaya\Core\Access\Automation\AutomationRuleValidator;
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;

/**
 * The only way a rule gets saved: the administration screen and the Setup IA
 * operation both come through here, so nobody writes rules by another path and
 * a rule that could never work never reaches the table.
 *
 * It validates in two stages, and reports every problem of a stage at once:
 * first the shape (AutomationRuleParser: known keys, known operators, nesting
 * depth), then the schema (AutomationRuleValidator: the entity, fields and
 * relations exist, formulas parse, the mode fits the event). A rule is saved
 * only if both pass.
 *
 * Activating a rule validates it again: a rule saved when it was valid can stop
 * being so if a field it uses was deleted since, and switching it on is the
 * moment it would start to matter.
 *
 * No Symfony imports.
 */
final class AutomationAdministrator
{
    public const ORIGINS = ['manual', 'setupIa'];

    private const MAX_NAME_LENGTH = 150;

    public function __construct(
        private readonly AutomationRuleGatewayInterface $rules,
        private readonly AutomationRuleParser $parser,
        private readonly AutomationRuleValidator $validator,
        private readonly IdGeneratorInterface $ids,
        private readonly ?\Xplaya\Core\Access\Contract\ScheduleCalculatorInterface $schedules = null,
        private readonly ?\Xplaya\Core\Access\Contract\TimeZoneProviderInterface $zone = null,
    ) {
    }

    /**
     * @param array<mixed> $conditions Decoded JSON, in the documented rule format.
     * @param array<mixed> $actions    Decoded JSON, in the documented rule format.
     * @return string The id of the new rule.
     * @throws InvalidAutomationRuleException When anything about the rule is wrong; lists every problem found.
     */
    public function create(
        string $name,
        string $entityName,
        string $event,
        string $executionMode,
        array $conditions,
        array $actions,
        string $origin = 'manual',
        bool $isActive = true,
        ?string $schedule = null,
        string $repeatPolicy = 'once',
    ): string {
        $name = trim($name);
        $this->assertValid($name, $entityName, $event, $executionMode, $conditions, $actions);
        [$schedule, $repeatPolicy, $nextRunAt] = $this->scheduling($event, $schedule, $repeatPolicy);

        if (!in_array($origin, self::ORIGINS, true)) {
            throw new InvalidAutomationRuleException([sprintf('origin: "%s" no es un origen válido (%s).', $origin, implode(', ', self::ORIGINS))]);
        }

        $id = $this->ids->generate();
        $this->rules->insert($id, $name, $entityName, $event, $executionMode, $isActive, $conditions, $actions, $origin, $this->nextSortOrder($entityName), $schedule, $repeatPolicy, $nextRunAt);

        return $id;
    }

    /**
     * The entity and the origin never change: the rule's conditions and
     * actions refer to the fields of its entity, so pointing it at another one
     * means writing a new rule.
     *
     * @param array<mixed> $conditions
     * @param array<mixed> $actions
     * @throws InvalidAutomationRuleException
     * @throws \LogicException When the rule does not exist.
     */
    public function update(string $id, string $name, string $event, string $executionMode, array $conditions, array $actions, ?string $schedule = null, string $repeatPolicy = 'once'): void
    {
        $current = $this->find($id);
        $name = trim($name);
        $this->assertValid($name, $current['entityName'], $event, $executionMode, $conditions, $actions);
        [$schedule, $repeatPolicy, $nextRunAt] = $this->scheduling($event, $schedule, $repeatPolicy);
        // Keep the planned moment while the timetable is the same.
        if ($event === 'scheduled' && $schedule === ($current['schedule'] ?? null) && ($current['nextRunAt'] ?? null) !== null) {
            $nextRunAt = $current['nextRunAt'];
        }

        $this->rules->update($id, $name, $event, $executionMode, $current['isActive'], $conditions, $actions, $current['sortOrder'], $schedule, $repeatPolicy, $nextRunAt);
    }

    /**
     * @throws InvalidAutomationRuleException When switching on a rule that is no longer valid.
     * @throws \LogicException When the rule does not exist.
     */
    public function setActive(string $id, bool $isActive): void
    {
        $rule = $this->find($id);

        if ($isActive) {
            $this->assertValid($rule['name'], $rule['entityName'], $rule['event'], $rule['executionMode'], $rule['conditions'], $rule['actions']);
        }

        $this->rules->setActive($id, $isActive);

        // A rule switched on starts from its next moment, not from the ones it missed.
        if ($isActive && $rule['event'] === 'scheduled') {
            [, , $nextRunAt] = $this->scheduling('scheduled', $rule['schedule'] ?? null, $rule['repeatPolicy'] ?? 'once');
            $this->rules->update($id, $rule['name'], $rule['event'], $rule['executionMode'], true, $rule['conditions'], $rule['actions'], $rule['sortOrder'], $rule['schedule'], $rule['repeatPolicy'] ?? 'once', $nextRunAt);
        }
    }

    /**
     * Moves a rule one place earlier or later among the rules that run at the
     * same moment and in the same mode. $together is that group, in execution
     * order.
     *
     * @param array<int, string> $together Rule ids.
     * @throws \LogicException When the rule does not exist.
     */
    public function move(string $id, int $offset, array $together): void
    {
        $from = array_search($id, $together, true);
        $to = $from === false ? null : $from + ($offset < 0 ? -1 : 1);
        if ($to === null || !isset($together[$to])) {
            return;
        }
        [$together[$from], $together[$to]] = [$together[$to], $together[$from]];

        $this->reorder($together);
    }

    /**
     * Puts some rules of one entity in the given order. They share out the
     * places they already had, so the other rules of the entity stay where
     * they were; the whole entity is renumbered so the order is unambiguous.
     *
     * @param array<int, string> $ids Rule ids, first to run first.
     * @throws \LogicException When the first rule does not exist.
     */
    public function reorder(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $entity = $this->find($ids[0])['entityName'];

        $all = array_values(array_filter($this->rules->findAll(), static fn (array $r): bool => $r['entityName'] === $entity));
        usort($all, static fn (array $a, array $b): int => [$a['sortOrder'], $a['createdAt'], $a['id']] <=> [$b['sortOrder'], $b['createdAt'], $b['id']]);

        $byId = array_column($all, null, 'id');
        $moved = [];
        foreach (array_unique($ids) as $id) {
            if (isset($byId[$id])) {
                $moved[] = $byId[$id];
            }
        }
        $movedIds = array_column($moved, 'id');

        foreach ($all as $position => $row) {
            if (in_array($row['id'], $movedIds, true)) {
                $row = array_shift($moved);
            }
            if ($row['sortOrder'] !== $position) {
                $this->rules->update($row['id'], $row['name'], $row['event'], $row['executionMode'], $row['isActive'], $row['conditions'], $row['actions'], $position, $row['schedule'] ?? null, $row['repeatPolicy'] ?? 'once', $row['nextRunAt'] ?? null);
            }
        }
    }

    /**
     * Soft delete. The runs already logged keep the copy of the rule's name
     * they took when they started.
     *
     * @throws \LogicException When the rule does not exist.
     */
    public function delete(string $id): void
    {
        $this->find($id);
        $this->rules->delete($id);
    }

    /**
     * @return array{id: string, name: string, entityName: string, event: string, executionMode: string, isActive: bool, conditions: array<mixed>, actions: array<mixed>, origin: string, sortOrder: int, createdAt: string, modifiedAt: string}
     * @throws \LogicException When the rule does not exist.
     */
    public function find(string $id): array
    {
        return $this->rules->find($id)
            ?? throw new \LogicException(sprintf('No existe la regla automática "%s".', $id));
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        return $this->rules->findAll();
    }

    /**
     * @param array<mixed> $conditions
     * @param array<mixed> $actions
     * @throws InvalidAutomationRuleException
     */
    private function assertValid(string $name, string $entityName, string $event, string $executionMode, array $conditions, array $actions): void
    {
        $issues = [];

        if ($name === '') {
            $issues[] = 'name: la regla necesita un nombre.';
        } elseif (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            $issues[] = sprintf('name: no puede pasar de %d caracteres.', self::MAX_NAME_LENGTH);
        }

        if (!in_array($event, AutomationRule::EVENTS, true)) {
            $issues[] = sprintf('event: "%s" no es un evento válido (%s).', $event, implode(', ', AutomationRule::EVENTS));
        }

        $mode = AutomationMode::tryFrom($executionMode);
        if ($mode === null) {
            $issues[] = sprintf('executionMode: "%s" no es un modo válido (atomic, eventual).', $executionMode);
        }

        // Shape first: the schema checks need typed conditions and actions.
        $parsed = null;
        try {
            $parsed = $this->parser->parseDefinition($conditions, $actions);
        } catch (InvalidAutomationRuleException $e) {
            $issues = [...$issues, ...$e->issues];
        }

        if ($issues === [] && $parsed !== null && $mode !== null) {
            try {
                $this->validator->validate($entityName, $event, $mode, $parsed[0], $parsed[1]);
            } catch (InvalidAutomationRuleException $e) {
                $issues = $e->issues;
            }
        }

        if ($issues !== []) {
            throw new InvalidAutomationRuleException($issues);
        }
    }

    /**
     * The timetable of a scheduled rule, checked, and the first moment it
     * fires (in UTC, as stored). Any other rule carries none.
     *
     * @return array{0: ?string, 1: string, 2: ?string}
     * @throws InvalidAutomationRuleException
     */
    private function scheduling(string $event, ?string $schedule, string $repeatPolicy): array
    {
        if ($event !== 'scheduled') {
            return [null, 'once', null];
        }

        $schedule = $schedule === null ? '' : trim($schedule);
        $issues = [];
        if ($this->schedules === null || $schedule === '' || !$this->schedules->isValid($schedule)) {
            $issues[] = 'schedule: escribe una programación válida (cinco campos de cron, por ejemplo "0 8 * * 1-5").';
        }
        if (!in_array($repeatPolicy, AutomationRule::REPEAT_POLICIES, true)) {
            $issues[] = sprintf('repeatPolicy: "%s" no es válida (%s).', $repeatPolicy, implode(', ', AutomationRule::REPEAT_POLICIES));
        }
        if ($issues !== []) {
            throw new InvalidAutomationRuleException($issues);
        }

        $zone = $this->zone?->timeZone() ?? 'UTC';
        $next = $this->schedules->nextRunAfter($schedule, new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $zone);

        return [$schedule, $repeatPolicy, $next->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
    }

    private function nextSortOrder(string $entityName): int
    {
        $max = -1;
        foreach ($this->rules->findAll() as $rule) {
            if ($rule['entityName'] === $entityName) {
                $max = max($max, $rule['sortOrder']);
            }
        }

        return $max + 1;
    }
}
