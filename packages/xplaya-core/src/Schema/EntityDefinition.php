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
 * pienso que debiera ser más dinámico, manejable desde su clase" (docs/04).
 *
 * Note what this class is NOT: it is not what the engine talks to. Its only
 * job towards the rest of the system is toMeta(), which produces the
 * EntityMeta that ScopeResolver, FieldSecurity and DataAccess actually
 * consume. Phase 2's Entity Manager will build those same EntityMeta
 * objects from `entity_definition` / `field_definition` rows without
 * subclassing anything here, and the engine will not notice - which is the
 * whole point of the split (docs/04 §1).
 *
 * The 4th quarter of the Clase/Modelo/Layout/i18n proposal, i18n, stays
 * outside as JSON per locale: translated text is data a translator edits,
 * and folding it into a PHP class would mean a deploy to add a language.
 */
abstract class EntityDefinition
{
    /** Matches entity_type.name, e.g. 'Account'. */
    abstract public function name(): string;

    /**
     * Nombre LOGICO de la tabla, sin prefijo: 'account'. El fisico lo
     * arma TableNaming en toMeta(), y es el unico que ve el motor.
     * Una definicion no sabe -ni debe saber- con que prefijo se
     * instalo la instancia (docs/11 §5).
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
        );
    }
}
