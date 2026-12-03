<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * A SOURCE of entity metadata - Phase 1's source, to be precise: one
 * hand-written PHP class per fixed entity, holding what EspoCRM spreads
 * across entityDefs, clientDefs, scopes, recordDefs and a layouts file per
 * view. Cristian's own words: "el manejo de entidades usa muchos archivos...
 * pienso que debiera ser más dinámico, manejable desde su clase".
 *
 * Note what this class is NOT: it is not what the engine talks to. Its only
 * job towards the rest of the system is toMeta(), which produces the
 * EntityMeta that ScopeResolver, FieldSecurity and DataAccess actually
 * consume. Phase 2's Entity Manager will build those same EntityMeta
 * objects from `entity_definition` / `field_definition` rows without
 * subclassing anything here, and the engine will not notice - which is the
 * whole point of the split.
 *
 * The 4th quarter of the Clase/Modelo/Layout/i18n proposal, i18n, stays
 * outside as JSON per locale: translated text is data a translator edits,
 * and folding it into a PHP class would mean a deploy to add a language.
 *
 * @api
 */
abstract class EntityDefinition
{
    /** Matches entity_type.name, e.g. 'Account'. */
    abstract public function name(): string;

    /**
     * Nombre LOGICO de la tabla, sin prefijo: 'account'. El fisico lo
     * arma TableNaming en toMeta(), y es el unico que ve el motor.
     * Una definicion no sabe -ni debe saber- con que prefijo se
     * instalo la instancia.
     */
    abstract public function table(): string;

    /** The "Modelo": @return array<int, FieldDefinition> */
    abstract public function fields(): array;

    /** @return array<int, RelationDefinition> */
    public function relations(): array
    {
        return [];
    }

    /** Whether the entity has an assignedUserId field (ACL 'own' scope). */
    abstract public function supportsOwnScope(): bool;

    /** Whether the entity participates in entity_team (ACL 'team' scope). */
    abstract public function supportsTeamScope(): bool;

    /** The "Layout". */
    abstract public function layout(): Layout;

    /**
     * Nombres logicos que el cuadro de busqueda de EntityListPageController
     * compara contra el termino (ver EntityMeta::$searchFields). Default
     * igual al fijo que regia para TODA entidad antes de esto ser
     * declarable - la mayoria de entidades de codigo (Account, Contact,
     * Task, User, Team, Role) tiene 'name'/'description' o 'firstName'/
     * 'lastName', asi que no hace falta sobrescribir nada. Una entidad SIN
     * ninguno de esos cuatro campos (ver LabelDefinition) debe sobrescribir
     * esto - de lo contrario buildSearchColumns() no encuentra ninguna
     * columna real y el termino de busqueda se descarta en silencio, sin
     * tirar ningun error: se ve como una busqueda "que no anda", nunca como
     * una excepcion.
     *
     * @return array<int, string>
     */
    public function searchFields(): array
    {
        return EntityMeta::DEFAULT_SEARCH_FIELDS;
    }

    /**
     * (B039) Si true, el listado de esta entidad manda directo a "Editar"
     * en vez de "Ver" al hacer click en un registro - ver el docblock de
     * EntityMeta::$editableByDefault para el mecanismo completo. false por
     * defecto: la mayoría de entidades de negocio quiere revisar antes de
     * editar, así que esto es un opt-in explícito, no la regla. LabelDefinition
     * es el override de referencia.
     */
    public function editableByDefault(): bool
    {
        return false;
    }

    /**
     * Si true, los registros de esta entidad dejan historial de actividad
     * (ver EntityMeta::$recordsHistory). Una entidad de catálogo lo apaga.
     */
    public function recordsHistory(): bool
    {
        return true;
    }

    /**
     * The one and only bridge into the engine. Everything downstream sees
     * the result of this call and never this object.
     */
    final public function toMeta(TableNaming $naming): EntityMeta
    {
        return new EntityMeta(
            name: $this->name(),
            table: $naming->physical($this->table()),
            supportsOwnScope: $this->supportsOwnScope(),
            supportsTeamScope: $this->supportsTeamScope(),
            fields: $this->fields(),
            relations: array_map(
                fn (RelationDefinition $r): RelationDefinition => new RelationDefinition(
                    name: $r->name,
                    type: $r->type,
                    targetEntity: $r->targetEntity,
                    viaTable: $r->viaTable === null ? null : $naming->physical($r->viaTable),
                ),
                $this->relations(),
            ),
            layout: $this->layout(),
            searchFields: $this->searchFields(),
            editableByDefault: $this->editableByDefault(),
            recordsHistory: $this->recordsHistory(),
        );
    }
}
