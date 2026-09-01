<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

use Xplaya\Core\Access\Contract\DataAccessInterface;

/**
 * Shape of a relation, for documentation/tooling purposes (the future
 * Entity Manager UI, mainly) - relate() in DataAccessInterface does not
 * branch on this today, it is told the relation name and re-derives the
 * join itself (see docs/03, relate() section).
 */
enum RelationType: string
{
    /** Plain FK-less reference held as a column on THIS entity (e.g. Contact.accountId). */
    case BelongsTo = 'belongsTo';

    /** Reverse of BelongsTo, or a set held via a dedicated junction table (e.g. Account -> Contacts via account_contact). */
    case HasMany = 'hasMany';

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
