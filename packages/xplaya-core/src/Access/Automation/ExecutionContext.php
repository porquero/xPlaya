<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

use Xplaya\Core\Access\UserContext;

/**
 * What one run of one rule carries from action to action: who it acts as, the
 * change that triggered it, the records its actions have created so far, and
 * how many actions it has executed (to enforce the cap).
 *
 * @internal Used by ActionRunner and AutomationEngine.
 */
final class ExecutionContext
{
    public int $actionsRun = 0;

    /** The rule being run and the 1-based step inside it: they tell apart the calls to an external system that different steps queue. */
    public string $ruleId = '';

    public int $step = 0;

    /** @var array<string, string> alias => id of the record a createRecord created. */
    public array $created = [];

    public function __construct(
        public readonly UserContext $actor,
        public readonly RecordChange $change,
        /** @var (\Closure(string, array<string, mixed>, ?string): mixed)|null The lookup() function, bound to the actor. */
        public readonly ?\Closure $lookup = null,
    ) {
    }

    /**
     * What expressions can see besides the scope record's own fields.
     *
     * @return array{previous: array<string, mixed>, target: array<string, mixed>, created: array<string, string>, lookup?: \Closure}
     */
    public function expressionContext(): array
    {
        $context = [
            'previous' => $this->change->previous(),
            'target' => $this->change->current(),
            'created' => $this->created,
        ];

        if ($this->lookup !== null) {
            $context['lookup'] = $this->lookup;
        }

        return $context;
    }
}
