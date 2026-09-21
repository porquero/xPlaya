<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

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
     * @param bool $isManaged Whether this relation was declared through the
     *        Entity Manager (a row in xplaya_relation_definition,
     *        Admin\SchemaSynchronizer::createRelation()/
     *        createManyToManyRelation()) rather than hardcoded in a
     *        *Definition class. Always false for a code-declared relation -
     *        every existing call site of this constructor predates this
     *        parameter and none of them pass it, on purpose: 'teams' on
     *        TaskDefinition, 'users'/'roles' on TeamDefinition/UserDefinition/
     *        RoleDefinition, etc. already have their own dedicated,
     *        purpose-built write path (HumanUserGatewayInterface::
     *        replaceUserTeams(), Access\DataAccess::replaceTeams()) and a
     *        bespoke UI - B004's generic junction attach/detach
     *        (Access\DataAccess::attachManyToMany()/detachManyToMany(),
     *        Http\Controller\EntityRelationAttachController/
     *        EntityRelationDetachController, the "related records" panel on
     *        EntityDetailPageController) only ever activates for a
     *        ManyToMany relation with $isManaged true - an administrator
     *        actually created it via the Entity Manager - so it can never
     *        grow a second, competing write path onto a system table an
     *        existing screen already owns.
     */
    public function __construct(
        public readonly string $name,
        public readonly RelationType $type,
        public readonly string $targetEntity,
        public readonly ?string $viaTable = null,
        public readonly bool $isManaged = false,
    ) {
    }
}
