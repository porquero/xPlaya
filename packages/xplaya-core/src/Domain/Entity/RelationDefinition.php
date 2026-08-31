<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Entity;

final class RelationDefinition
{
    /**
     * @param string $name Logical relation name, e.g. 'contacts', 'teams', 'parent'
     * @param string $targetEntity Entity name from entity_type, or '*' for a
     *        polymorphic target (LinkParent/PolymorphicChildren)
     * @param string|null $viaTable Junction table for HasMany/ManyToMany
     *        (e.g. 'account_contact', or the generic 'entity_team' for the
     *        'teams' relation on any entity) - null when the relation is
     *        resolved through a column instead (BelongsTo, LinkParent,
     *        PolymorphicChildren)
     */
    public function __construct(
        public readonly string $name,
        public readonly RelationType $type,
        public readonly string $targetEntity,
        public readonly ?string $viaTable = null,
    ) {
    }
}
