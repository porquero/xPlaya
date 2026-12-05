<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Help;

/** What the validator found in one entry: the content when it is sound, and every problem when it is not. */
final class ValidatedHelp
{
    /** @param list<string> $issues */
    public function __construct(
        public readonly ?HelpEntry $content,
        public readonly ?int $version,
        public readonly array $issues,
    ) {
    }

    public function isValid(): bool
    {
        return $this->issues === [] && $this->content !== null;
    }
}
