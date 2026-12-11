<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * What just happened to a record: the three things a save can be.
 *
 * A rule is bound to one of four events (afterCreate, afterUpdate,
 * afterCreateOrUpdate, afterDelete); the third is not a thing that happens,
 * it is a rule that wants to hear about both a creation and an update. So
 * one kind of change matches up to two rule events.
 */
enum ChangeKind: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';

    /** Not a save: the scheduler looking at a record on its timetable. */
    case Scheduled = 'scheduled';

    /**
     * The rule events that must be consulted when this kind of change happens.
     *
     * @return array<int, string>
     */
    public function ruleEvents(): array
    {
        return match ($this) {
            self::Created => ['afterCreate', 'afterCreateOrUpdate'],
            self::Updated => ['afterUpdate', 'afterCreateOrUpdate'],
            self::Deleted => ['afterDelete'],
            self::Scheduled => ['scheduled'],
        };
    }
}
