<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/** What one run of a scheduled read did, as numbers an administrator can read. */
final class PullReport
{
    public int $read = 0;

    public int $created = 0;

    public int $updated = 0;

    public int $unchanged = 0;

    /** Values that had no translation in the value map and so were not written. */
    public int $warnings = 0;

    /** Items that could not be saved; the run went on with the rest. */
    public int $errors = 0;

    /** More was left than one run reads, so the rest waits for the next one. */
    public bool $truncated = false;

    /** The run could not read at all (no answer, a refusal, an unreadable body). */
    public ?string $error = null;

    /** The first problem of an item, as an example of what went wrong. */
    public ?string $firstProblem = null;

    public int $durationMs = 0;

    public function __construct(public readonly string $operationId, public readonly string $trigger = 'schedule')
    {
    }

    public function problem(string $text): void
    {
        $this->firstProblem ??= mb_substr($text, 0, 300);
    }

    /** @return 'ok'|'partial'|'failed' */
    public function status(): string
    {
        if ($this->error !== null) {
            return 'failed';
        }

        return $this->errors > 0 || $this->warnings > 0 || $this->truncated ? 'partial' : 'ok';
    }
}
