<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Query\AggregateCriteria;
use Xplaya\Core\Access\Query\AggregateResult;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\Query\ResultCollection;
use Xplaya\Core\Access\UserContext;

/**
 * The single entry point to any read or write of the business entities.
 * No repository, application service, HTTP controller, or third-party
 * plugin/BI tool builds its own permission WHERE clause or decides which
 * fields to return - everything goes through here.
 *
 * $entityType is always a name from entity_type (e.g. 'Account'), never a
 * domain class name - keeps this interface agnostic of how each entity is
 * modeled under Schema/Definition.
 *
 * @api
 */
interface DataAccessInterface
{
    /**
     * @return array<string, mixed>|null null if it does not exist or there is no read access
     */
    public function find(string $entityType, string $id, UserContext $actor): ?array;

    public function list(string $entityType, QueryCriteria $criteria, UserContext $actor): ResultCollection;

    /**
     * Counts, sums, averages and ratios grouped by up to two fields, over the
     * records this actor can read. Same ACL as list(): the scope predicate
     * trims what is counted, and a field the actor cannot read is refused as a
     * measure, a group, a series or a filter.
     *
     * @throws \InvalidArgumentException For a malformed criteria (no measures, a sum over a text field, a date group without granularity, ...).
     */
    public function aggregate(string $entityType, AggregateCriteria $criteria, UserContext $actor): AggregateResult;

    /**
     * The records an aggregate counted: same filters, period and chosen groups,
     * same permissions, but the rows themselves (what is behind a number).
     */
    public function listBehind(string $entityType, AggregateCriteria $criteria, int $limit, int $offset, UserContext $actor): ResultCollection;

    /**
     * @param array<string, mixed> $data
     * @return string The id of the created record
     */
    public function create(string $entityType, array $data, UserContext $actor): string;

    /**
     * @param array<string, mixed> $changes
     */
    public function update(string $entityType, string $id, array $changes, UserContext $actor): void;

    /**
     * Gives the answer to an action-button field. Needs the role permission
     * `actionAnswer` and only READ access to the record (no edit permission
     * on the entity); only action-button fields may be in $changes. Everything else update() checks still applies.
     *
     * @param array<string, mixed> $changes
     */
    public function answerAction(string $entityType, string $id, array $changes, UserContext $actor): void;

    /**
     * Which of $entityType's Standard fields this actor may EDIT on THIS
     * row right now - the exact permission update() itself enforces
     * (row-scoped roles), exposed read-only so a form can
     * render a field this actor cannot edit as a non-submitting read-only
     * display instead of an input that update() would refuse on submit.
     * Empty when the actor cannot reach this row for Edit at
     * all - no permission, or the row does not exist - the same "no
     * access" shape find() uses, returning null rather than throwing.
     *
     * @return array<int, string> Logical field names
     */
    public function editableFieldNames(string $entityType, string $id, UserContext $actor): array;

    /**
     * Same idea as editableFieldNames() above, for the CREATE form - which
     * fields this actor may set on a record that does not exist yet.
     * Mirrors create()'s own role resolution (no row to scope
     * against). Empty when the actor has no Create permission on
     * $entityType at all.
     *
     * @return array<int, string> Logical field names
     */
    public function creatableFieldNames(string $entityType, UserContext $actor): array;

    /**
     * Fields this actor may sort and filter a list by.
     *
     * @return array<int, string>
     */
    public function readableFieldNames(string $entityType, UserContext $actor): array;

    /**
     * The values a NEW record of $entityType starts with, from the default
     * expression of each field this actor can fill in: logical field name =>
     * value. A field whose expression fails or finds nothing is simply left
     * out - a broken default never blocks creating a record.
     *
     * @return array<string, string>
     */
    public function evaluatedDefaults(string $entityType, UserContext $actor): array;

    /**
     * Whether this actor has ANY Edit access to $entityType at all,
     * without being scoped to one row - the same "does this role even
     * have a foot in the door" question creatableFieldNames() answers for
     * Create. Exists so a list view can hide the "Editar" action entirely
     * for a role with zero edit permission on the whole entity (a
     * read-only role, for instance), without paying for a per-row check
     * on every row of the page. The row-scoped case (own/team access that
     * does not reach a PARTICULAR row) keeps finding out at submit time,
     * exactly as accepted for the CRUD UI before B003 closed part of it -
     * closing that gap too would mean a per-row editableFieldNames() call
     * for every row of a list, which is the N+1 maskRows() already goes
     * out of its way to avoid for Read.
     */
    public function canEditAny(string $entityType, UserContext $actor): bool;

    /**
     * Si este actor tiene algún acceso de lectura a la entidad (propio,
     * de equipo o total). Solo mira la entidad, no una fila: sirve para
     * decidir qué ofrecer en el menú, no para autorizar una lectura.
     */
    public function canReadAny(string $entityType, UserContext $actor): bool;

    /**
     * Ids del registro anterior y siguiente a $id, en el mismo orden que el
     * listado por defecto (más reciente primero) y solo entre los que este
     * actor puede leer. "previous" es el que queda justo arriba en el
     * listado. Cada uno es null si no existe en esa dirección.
     *
     * @return array{previous: ?string, next: ?string}
     */
    public function neighbours(string $entityType, string $id, UserContext $actor): array;

    /**
     * Misma idea que canEditAny() de arriba, para Delete: si este actor
     * tiene ALGUN acceso de borrado a $entityType, sin escopar a una fila
     * puntual. Existe para que una lista pueda mostrar la casilla de
     * seleccion y la accion masiva "Eliminar" solo cuando tiene sentido
     * (un rol de solo lectura no ve ni la columna), sin pagar un
     * isDeletable() por fila en toda la pagina - el caso de una fila
     * puntual fuera del alcance own/team de este actor sigue avisando
     * recien al enviar (delete() la rechaza igual, fila por fila), mismo
     * criterio que canEditAny() ya acepta para "Editar".
     */
    public function canDeleteAny(string $entityType, UserContext $actor): bool;

    /**
     * Soft delete only - sets `deleted = 1`, never a physical DELETE.
     */
    public function delete(string $entityType, string $id, UserContext $actor): void;

    /**
     * Whether this actor may delete THIS specific row right now - the
     * exact permission delete() itself enforces, exposed read-only so a
     * detail page can hide the "Eliminar" button instead of letting the
     * user submit and find out. Mirrors editableFieldNames()'s row+role
     * resolution, but returns a bool instead of a field list: deleting
     * has no field-level granularity to expose. False for a row that does
     * not exist or is out of this actor's reach - same "no access" shape
     * as editableFieldNames()'s empty array.
     */
    public function isDeletable(string $entityType, string $id, UserContext $actor): bool;

    /**
     * Navigates a relationship from a source record, re-evaluating the full
     * ACL of the target entity - never inherits the source's permission
     * "by proxy".
     */
    public function relate(
        string $sourceEntityType,
        string $sourceId,
        string $relationName,
        QueryCriteria $criteria,
        UserContext $actor,
    ): ResultCollection;

    /**
     * Narrow substring search over one entity's label field (its first
     * Layout::listFields entry, by convention) for relation
     * pickers. Deliberately NOT a generic filter language reserved for
     * later - this does exactly one thing, a LIKE on a
     * single column, under the exact same ACL as list()/find(). Degrades
     * to an unfiltered list (never an error) when the entity declares no
     * usable label field, or when this actor cannot read it - a picker is
     * more useful showing something than refusing outright.
     *
     * $total here is simply count($rows) (capped at $limit) - a picker has
     * no pagination, so the exact size of the full match set is not worth
     * a second query, unlike list()'s $total.
     *
     * $excludeRelatedToType/$excludeRelatedToId are an optional
     * pair: when both are given, rows already pointing at that specific
     * record via a BelongsTo back to it are left out of the result - the
     * "Seleccionar registros relacionados" picker passes its own
     * type/id here so it never re-offers what its table already lists.
     * Silently ignored (falls back to unfiltered) if $entityType has no
     * such relation - a stale request degrades, it does not fail.
     *
     * $onlyUnassignedTo ("Solo disponibles", on by default in that
     * same picker): when true and $excludeRelatedToType is given, rows are
     * required to have that BelongsTo column completely empty - stricter
     * than $excludeRelatedToId, which only rules out rows pointing at ONE
     * particular record. This is what stops a record already belonging to
     * a different parent of the same relation from being re-offered (and
     * silently re-parented) here. Takes priority over $excludeRelatedToId
     * when both are given.
     */
    public function searchLabel(
        string $entityType,
        string $term,
        UserContext $actor,
        int $limit = 20,
        ?string $excludeRelatedToType = null,
        ?string $excludeRelatedToId = null,
        bool $onlyUnassignedTo = false,
        ?string $forEntityType = null,
        ?string $forRelation = null,
    ): ResultCollection;

    /**
     * B004: links $sourceId to $targetId through a ManyToMany relation's
     * dedicated junction table. Only ever reaches a relation an
     * administrator declared through the Entity Manager
     * (Admin\SchemaSynchronizer::createManyToManyRelation()) -
     * throws \InvalidArgumentException for anything else, including every
     * hardcoded ManyToMany relation (Task.teams, User.roles, etc.), which
     * already has its own dedicated write path.
     *
     * Requires Action::Edit on the source record and Action::Read (only) on
     * the target - approved permission model, see the implementation's
     * docblock. Idempotent: attaching an already-attached pair is a no-op.
     */
    public function attachManyToMany(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void;

    /** The "Quitar" counterpart of attachManyToMany() - same scope and permission model. */
    public function detachManyToMany(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void;

    /**
     * Vincula $targetId al registro padre editando la clave foránea del hijo
     * (relación HasMany sin tabla puente). Exige Action::Edit sobre el hijo,
     * como cualquier edición suya, y además que la relación no esté bloqueada
     * por una dependencia del padre (RelationLockedException).
     */
    public function attachByForeignKey(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void;

    /** Contraparte de attachByForeignKey(): deja vacía la clave foránea del hijo. */
    public function detachByForeignKey(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void;

    /**
     * Nombres de las relaciones del registro que una dependencia deja de
     * solo lectura en su estado actual: no se puede agregar, seleccionar,
     * quitar ni modificar sus registros desde el padre. Vacío si el registro
     * no existe o no se puede leer, y siempre vacío para el actor Sistema.
     *
     * @return array<int, string>
     */
    public function lockedRelations(string $entityType, string $id, UserContext $actor): array;

    /** @throws \Xplaya\Core\Access\Exception\RelationLockedException si la relación está bloqueada para ese registro */
    public function assertRelationUnlocked(string $entityType, string $id, string $relationName, UserContext $actor): void;

    /**
     * Whether the record is locked (people cannot edit or delete it). False
     * when the record does not exist or the actor cannot read it.
     */
    public function isLocked(string $entityType, string $id, UserContext $actor): bool;

    /**
     * Which of $ids are locked. Pure state lookup, no permission check: the
     * caller passes ids of rows it already read.
     *
     * @param array<int, string> $ids
     * @return array<int, string>
     */
    public function lockedIds(string $entityType, array $ids): array;

    /**
     * Turns the lock of a record on or off. Needs Edit access to the row but is
     * not itself stopped by the lock, so a locked record can be unlocked.
     */
    public function setLocked(string $entityType, string $id, bool $locked, UserContext $actor): void;
}
