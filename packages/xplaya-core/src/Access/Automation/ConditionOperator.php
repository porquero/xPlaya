<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * What a rule condition checks. Every condition in a rule must hold for the
 * rule to run (they are joined by "and"; an "or" is a second rule).
 *
 * The first eight look at one field. "changed" and "was" compare against the
 * record as it was before this save, which is what lets a rule react to a
 * field BECOMING something instead of merely BEING something - without that,
 * editing an unrelated note on a paid sale would run the "paid" rule again.
 */
enum ConditionOperator: string
{
    case Equals = 'equals';
    case NotEquals = 'notEquals';
    case Empty = 'empty';
    case NotEmpty = 'notEmpty';
    case Changed = 'changed';
    case NotChanged = 'notChanged';
    case Was = 'was';
    case WasNot = 'wasNot';
    case Formula = 'formula';

    /** Whether the condition names a field (every operator but "formula"). */
    public function needsField(): bool
    {
        return $this !== self::Formula;
    }

    /** Whether the condition carries a value to compare against. */
    public function needsValue(): bool
    {
        return in_array($this, [self::Equals, self::NotEquals, self::Was, self::WasNot], true);
    }
}
