<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Selection;

/**
 * A named rule saying which records of an entity may be chosen when linking
 * them from another record. The default rule of an entity is what every
 * relation pointing at it inherits unless that relation overrides it.
 * Not an access control: it never hides a record the actor could read.
 */
final class SelectionRule
{
    public function __construct(
        public readonly string $id,
        public readonly string $entityName,
        public readonly string $name,
        public readonly SelectionGroup $conditions,
        public readonly bool $enforce = true,
        public readonly bool $isDefault = false,
    ) {
    }
}
