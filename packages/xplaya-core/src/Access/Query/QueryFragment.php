<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

final class QueryFragment
{
    /**
     * @param array<string, mixed> $parameters
     */
    public function __construct(
        public readonly string $sql,
        public readonly array $parameters,
    ) {
    }
}
