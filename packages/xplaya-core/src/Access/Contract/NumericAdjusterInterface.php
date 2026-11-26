<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\UserContext;

/**
 * Adds to (or subtracts from) a numeric field of one record, in a single
 * statement the database evaluates.
 *
 * It is a separate contract from DataAccessInterface on purpose.
 * DataAccessInterface is the public contract that extensions implement and
 * decorate; adding a method to it would break every one of them. DataAccess
 * implements both.
 *
 * The permission engine applies exactly as for update(): the actor needs Edit
 * on the record, and the field must be one it may edit.
 */
interface NumericAdjusterInterface
{
    /**
     * @param string $delta A plain decimal number as text ('10', '-2.5'); negative subtracts.
     * @throws \Xplaya\Core\Access\Exception\AccessException When the actor may not edit the record or the field.
     */
    public function adjustNumeric(string $entityType, string $id, string $field, string $delta, UserContext $actor): void;
}
