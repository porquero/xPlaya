<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * A rule definition does not have the required shape. Carries every problem
 * found, not just the first, each prefixed with where it is ("actions[1].set[0]:
 * ..."): the people and agents who fix a rule from this message do better
 * with the whole list at once than one error per attempt.
 *
 * An InvalidArgumentException, so the HTTP API already answers it with a 422.
 */
final class InvalidAutomationRuleException extends \InvalidArgumentException
{
    /** @param array<int, string> $issues */
    public function __construct(public readonly array $issues)
    {
        parent::__construct('La regla no es válida: ' . implode(' ', $issues));
    }
}
