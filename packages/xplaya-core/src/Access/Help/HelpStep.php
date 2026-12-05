<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Help;

/** One step of a help entry: a sentence in minimal Markdown and, optionally, the screen where it is done. */
final class HelpStep
{
    public function __construct(
        public readonly string $text,
        public readonly ?string $context = null,
    ) {
    }

    /** @return array{text: string, context?: string} */
    public function toArray(): array
    {
        return $this->context === null
            ? ['text' => $this->text]
            : ['text' => $this->text, 'context' => $this->context];
    }
}
