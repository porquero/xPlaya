<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

/** A template that cannot be saved; lists every problem found at once. */
final class InvalidPrintTemplateException extends \InvalidArgumentException
{
    /** @param list<string> $issues */
    public function __construct(public readonly array $issues)
    {
        parent::__construct(implode(' ', $issues));
    }
}
