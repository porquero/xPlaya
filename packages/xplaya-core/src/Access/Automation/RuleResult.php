<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/** What happened to one rule during one run of the engine. */
final class RuleResult
{
    public const DONE = 'done';
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';

    /** The rule's conditions did not hold. */
    public const REASON_CONDITIONS = 'conditions';

    /** Another run already claimed this exact trigger. */
    public const REASON_CLAIMED = 'claimed';

    /** The same rule is already running for this same record further up the chain. */
    public const REASON_CYCLE = 'cycle';

    private function __construct(
        public readonly string $ruleId,
        public readonly string $ruleName,
        public readonly string $status,
        public readonly ?string $reason,
        public readonly int $step,
        public readonly ?string $error,
    ) {
    }

    public static function done(string $ruleId, string $ruleName, int $steps): self
    {
        return new self($ruleId, $ruleName, self::DONE, null, $steps, null);
    }

    public static function skipped(string $ruleId, string $ruleName, string $reason): self
    {
        return new self($ruleId, $ruleName, self::SKIPPED, $reason, 0, null);
    }

    public static function failed(string $ruleId, string $ruleName, int $step, string $error): self
    {
        return new self($ruleId, $ruleName, self::FAILED, null, $step, $error);
    }
}
