<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

final class ScopePredicate
{
    /**
     * @param array<int, string> $contributingRoleIds
     */
    private function __construct(
        public readonly bool $fullAccess,
        public readonly bool $noAccess,
        public readonly ?QueryFragment $where,
        public readonly array $contributingRoleIds,
    ) {
    }

    public static function full(array $contributingRoleIds): self
    {
        return new self(true, false, null, $contributingRoleIds);
    }

    public static function denied(): self
    {
        return new self(false, true, null, []);
    }

    public static function conditional(QueryFragment $where, array $contributingRoleIds): self
    {
        return new self(false, false, $where, $contributingRoleIds);
    }
}
