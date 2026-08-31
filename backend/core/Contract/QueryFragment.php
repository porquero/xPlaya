<?php

declare(strict_types=1);

namespace Xplaya\Core\Contract;

/**
 * A parameterized SQL fragment (WHERE condition + its named parameters).
 * Never interpolated directly - composed through the query builder in
 * Infrastructure/Persistence. See docs/03 on the choice of Doctrine DBAL
 * as the underlying query builder.
 */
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
