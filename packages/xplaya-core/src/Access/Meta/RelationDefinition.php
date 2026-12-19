<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * @api
 */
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
        public readonly ?bool $showCreateButton = null,
        public readonly ?bool $showAttachButton = null,
        /**
         * B005 (self-relations y relaciones multiples entre el mismo par):
         * para una relacion BelongsTo o HasMany declarada por
         * Admin\SchemaSynchronizer::createRelation() (fkColumn != null en
         * xplaya_relation_definition), el nombre logico de la relacion
         * RECIPROCA del mismo par - lo que belongs_to_name/has_many_name
         * significan el uno para el otro en esa misma fila. Antes de esto,
         * Access\DataAccess::relate() encontraba la columna FK buscando,
         * por tipo y entidad destino, "la" relacion BelongsTo que apunta de
         * vuelta - seguro mientras el esquema garantizaba una sola relacion
         * por par; una vez que eso deja de ser cierto (un self-relation con
         * dos nombres distintos, p. ej. "padre"/"revisor" sobre la misma
         * entidad, o dos relaciones normales entre el mismo par), esa
         * busqueda por tipo+entidad puede encontrar mas de un candidato y
         * elegir el equivocado en silencio. Con este nombre, relate() ya
         * sabe exactamente que columna FK usar sin tener que adivinar entre
         * varias - ver DataAccess::fkColumnFor(). Null para toda relacion
         * ManyToMany/LinkParent/PolymorphicChildren (nunca pasan por ese
         * camino) y para toda relacion hardcodeada en una *Definition de
         * codigo (ninguna de esas es HasMany-sin-junction hoy).
         */
        public readonly ?string $counterpartName = null,
        /**
         * Si el panel de esta relación se muestra en el detalle del registro
         * (por defecto sí) y en qué posición (null = orden natural, después
         * de las que tienen posición). Se configuran por entidad padre en
         * layout/relations.
         */
        public readonly bool $visible = true,
        public readonly ?int $position = null,
        /**
         * El panel de registros hijos se muestra como grilla editable en vez
         * de tabla de solo lectura. Solo tiene sentido para una relación
         * HasMany por clave foránea; qué columnas se editan lo decide cada
         * campo (la misma regla de edición del registro), no esta bandera.
         */
        public readonly bool $gridEdit = false,
    ) {
    }

    /**
     * B048, pedido de Cristian: "los botones ... son opcionales segun
     * contexto del proceso y relacion padre-hijo" - un apartado propio de
     * la entidad PADRE (Admin\SchemaSynchronizer::setRelationButtonLayout(),
     * "layout/relations") deja pisar, PARA ESTA relacion especifica, el
     * default global que la entidad HIJA ya trae en su propio
     * Access\Meta\Layout::$smallListShowCreateButton /
     * $smallListShowAttachButton (layout/small-list de esa entidad). null
     * en $showCreateButton/$showAttachButton de arriba es "heredar" - ni
     * mostrado ni ocultado a proposito para esta relacion puntual, cae al
     * default de la entidad hija - por eso estos dos metodos reciben ese
     * default como parametro en vez de asumir true ellos mismos: quien
     * ya sabe cual es ese default (EntityDetailPageController::
     * relatedSections(), que tiene $targetMeta a mano) es el unico que
     * puede resolver la cadena completa.
     *
     * PHP puro, sin ningun acceso a datos - por eso es seguro llamarlo
     * directo desde un test unitario sin construir nada mas que un
     * RelationDefinition (ver RelationDefinitionTest).
     */
    public function effectiveShowCreateButton(bool $entityDefault): bool
    {
        return $this->showCreateButton ?? $entityDefault;
    }

    public function effectiveShowAttachButton(bool $entityDefault): bool
    {
        return $this->showAttachButton ?? $entityDefault;
    }
}
