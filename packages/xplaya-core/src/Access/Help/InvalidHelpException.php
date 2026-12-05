<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Help;

/** Help content that cannot be saved or imported; lists every problem found at once, each one on its own. */
final class InvalidHelpException extends \InvalidArgumentException
{
    /** @param list<string> $issues */
    public function __construct(public readonly array $issues)
    {
        parent::__construct(implode(' ', $issues));
    }
}
