<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

use Xplaya\Core\Access\Contract\DataAccessInterface;

/**
 * Shape of a relation, for documentation/tooling purposes (the future
 * Entity Manager UI, mainly) - relate() in DataAccessInterface does not
 * branch on this today, it is told the relation name and re-derives the
 * join itself.
 *
 * @api
 */
enum RelationType: string
{
    /** Plain FK-less reference held as a column on THIS entity (e.g. Contact.accountId). */
    case BelongsTo = 'belongsTo';

    /** Reverse of BelongsTo, or a set held via a dedicated junction table (e.g. Account -> Contacts via account_contact). */
    case HasMany = 'hasMany';

    /**
     * B005 (Uno a Uno): the reciprocal side of a BelongsTo whose FK column
     * carries a UNIQUE constraint (Admin\SchemaSynchronizer::
     * createOneToOneRelation()) - same physical shape as HasMany/BelongsTo
     * (a plain FK column on the OTHER entity, never on this one), but the
     * UNIQUE constraint caps the reverse lookup at zero-or-one rows instead
     * of a list. Resolved the same way HasMany-without-junction is
     * (Access\DataAccess::relateViaForeignKey(), via $counterpartName) -
     * relate() never assumes the DB constraint on its own, it just happens
     * to never see more than one row back. Displayed as a plain field, not
     * the "registros relacionados" panel HasMany/ManyToMany get - decision
     * de Cristian (ver B005).
     */
    case HasOne = 'hasOne';

    /** Both sides carry a dedicated junction table with no natural "owning" side (account_contact, viewed from either end). */
    case ManyToMany = 'manyToMany';

    /**
     * The EspoCRM-style polymorphic parent pointer (Task.parentType /
     * Task.parentId) - a record points at exactly one parent record of a
     * type decided at write time, never a join table.
     */
    case LinkParent = 'linkParent';

    /** The inverse of LinkParent, from the parent's side (e.g. Account -> its Tasks, filtered by parentType). */
    case PolymorphicChildren = 'polymorphicChildren';
}
