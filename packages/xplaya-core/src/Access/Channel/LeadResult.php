<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** What was saved, or what would be in a dry run. */
final class LeadResult
{
    /** @param array<string, string> $values */
    public function __construct(
        public readonly bool $created,
        public readonly ?string $recordId,
        public readonly array $values,
        public readonly bool $written,
    ) {
    }
}
