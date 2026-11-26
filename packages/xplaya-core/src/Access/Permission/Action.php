<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Permission;

/**
 * @api
 */
enum Action: string
{
    case Create = 'create';
    case Read = 'read';
    case Edit = 'edit';
    case Delete = 'delete';
}
