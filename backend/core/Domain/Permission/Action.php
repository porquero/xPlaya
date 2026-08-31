<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Permission;

/**
 * The 4 actions of the permission engine. Fixed by design - unlike entities
 * (see entity_type), Phase 2 is not expected to add new actions, so a closed
 * enum is correct here and does not need the same "catalog in the database"
 * treatment as entities.
 */
enum Action: string
{
    case Create = 'create';
    case Read = 'read';
    case Edit = 'edit';
    case Delete = 'delete';
}
