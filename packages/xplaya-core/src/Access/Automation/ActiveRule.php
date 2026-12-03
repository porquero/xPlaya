<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * Which automation rule is executing right now, if any. AutomationEngine sets
 * it around a rule's actions; the activity log reads it, so whatever a rule
 * writes to a record's history carries the rule that did it.
 *
 * One instance per request, shared. Rules can nest (a rule's own writes start
 * others), so a run restores whatever was active before it.
 */
final class ActiveRule
{
    private ?string $id = null;

    public function id(): ?string
    {
        return $this->id;
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function during(string $ruleId, \Closure $work): mixed
    {
        $previous = $this->id;
        $this->id = $ruleId;
        try {
            return $work();
        } finally {
            $this->id = $previous;
        }
    }
}
