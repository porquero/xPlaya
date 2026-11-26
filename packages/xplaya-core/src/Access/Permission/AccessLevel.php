<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Permission;

/**
 * @api
 */
enum AccessLevel: string
{
    case No = 'no';
    case Own = 'own';
    case Team = 'team';
    case All = 'all';
}
