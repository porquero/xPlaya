<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Entity;

use Xplaya\Core\Contract\EntityMeta;

/**
 * One PHP class per entity holds what EspoCRM spreads across several JSON
 * files (entityDefs, clientDefs, scopes, recordDefs, plus a layouts/*.json
 * per view) - Cristian's own words: "el manejo de entidades usa muchos
 * archivos... pienso que debiera ser más dinámico, manejable desde su
 * clase". This class is that answer, made concrete: a subclass declares
 * fields() (the "Modelo"), layout() (the "Layout"), table()/relations()
 * (the rest of the "Clase"), and everything else on this page is the
 * shared behavior every entity gets for free - the field-name mapping
 * (see FieldDefinition), and the bridge into the already-approved
 * DataAccess contracts (toMeta()). The 4th quarter of the proposal,
 * i18n, deliberately stays OUTSIDE this class as separate JSON files
 * (Resources/i18n/{locale}/{Entity}.json, unchanged from Phase 1) -
 * translated text is data a translator edits, not code, and folding it
 * into a PHP class would mean a deploy to add a language. See docs/04
 * for the full reasoning, including what Phase 2's Entity Manager would
 * need to add here to make this data-driven instead of hand-written.
 *
 * Phase 1 declares one hand-written subclass per fixed entity (User,
 * Team, Role, Account, Contact, Task) - exactly like EntityMeta's own
 * docblock already said about itself, this class is what Phase 2's
 * dynamic Entity Manager would generate from stored metadata instead of
 * from code, without changing anything that consumes it.
 */
abstract class EntityDefinition
{
    /** Matches entity_type.name, e.g. 'Account'. */
    abstract public function name(): string;

    /** Physical table, e.g. 'account'. */
    abstract public function table(): string;

    /** @return array<int, FieldDefinition> */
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

    abstract public function layout(): Layout;

    public function fieldByLogicalName(string $logicalName): ?FieldDefinition
    {
        foreach ($this->fields() as $field) {
            if ($field->logicalName === $logicalName) {
                return $field;
            }
        }

        return null;
    }

    public function fieldByColumn(string $column): ?FieldDefinition
    {
        foreach ($this->fields() as $field) {
            if ($field->column === $column) {
                return $field;
            }
        }

        return null;
    }

    /** Logical (camelCase) name -> physical column. Throws on an unknown field - never silently passes a name through. */
    public function columnFor(string $logicalName): string
    {
        return $this->fieldByLogicalName($logicalName)?->column
            ?? throw new \InvalidArgumentException("Unknown field '{$logicalName}' on entity '{$this->name()}'");
    }

    /** Physical column -> logical (camelCase) name. Used when translating a raw DB row back into an API-shaped array. */
    public function logicalNameFor(string $column): string
    {
        return $this->fieldByColumn($column)?->logicalName
            ?? throw new \InvalidArgumentException("Unknown column '{$column}' on entity '{$this->name()}'");
    }

    /** @return array<int, FieldDefinition> Fields subject to FieldSecurity - the only ones role_permission_field may reference. */
    public function securableFields(): array
    {
        return array_values(array_filter(
            $this->fields(),
            static fn (FieldDefinition $f) => $f->visibility === FieldVisibility::Standard,
        ));
    }

    /** @return array<int, FieldDefinition> Always readable, never independently restrictable (id, timestamps, audit ids, deleted). */
    public function systemFields(): array
    {
        return array_values(array_filter(
            $this->fields(),
            static fn (FieldDefinition $f) => $f->visibility === FieldVisibility::System,
        ));
    }

    /** @return array<int, FieldDefinition> Never returned through the generic CRUD path, regardless of role (e.g. passwordHash). */
    public function internalFields(): array
    {
        return array_values(array_filter(
            $this->fields(),
            static fn (FieldDefinition $f) => $f->visibility === FieldVisibility::Internal,
        ));
    }

    /**
     * Fields holding personal data, for the data-privacy features (view and
     * erase). Independent of permissions: this list is not consulted when
     * deciding what an actor may read. See docs/08.
     *
     * @return array<int, FieldDefinition>
     */
    public function personalDataFields(): array
    {
        return array_values(array_filter(
            $this->fields(),
            static fn (FieldDefinition $f) => $f->isPersonalData,
        ));
    }

    /** @return array<int, string> Logical names of securableFields() - see EntityMeta::$allowedFields. */
    public function securableFieldNames(): array
    {
        return array_map(static fn (FieldDefinition $f) => $f->logicalName, $this->securableFields());
    }

    /**
     * Bridges this definition into the already-approved DataAccess
     * contracts (docs/03) so ScopeResolver/FieldSecurity/DataAccess never
     * need to know this class exists - they only ever see an EntityMeta.
     */
    public function toMeta(): EntityMeta
    {
        return new EntityMeta(
            name: $this->name(),
            table: $this->table(),
            supportsOwnScope: $this->supportsOwnScope(),
            supportsTeamScope: $this->supportsTeamScope(),
            allowedFields: $this->securableFieldNames(),
        );
    }
}
