<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/** A rule as the engine runs it: parsed, with its conditions and actions as typed objects. */
final class AutomationRule
{
    /** The events a rule can be bound to. */
    public const EVENTS = ['afterCreate', 'afterUpdate', 'afterCreateOrUpdate', 'afterDelete', 'scheduled'];

    /**
     * When a scheduled rule may act again on the same record: never again
     * (once), at most once a day (daily), or every time the timetable fires
     * (each_run).
     */
    public const REPEAT_POLICIES = ['once', 'daily', 'each_run'];

    /**
     * @param array<int, RuleCondition> $conditions
     * @param array<int, RuleAction> $actions
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $entityName,
        public readonly string $event,
        public readonly AutomationMode $mode,
        public readonly array $conditions,
        public readonly array $actions,
    ) {
    }
}
