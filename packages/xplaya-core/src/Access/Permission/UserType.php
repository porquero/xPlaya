<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Permission;

/**
 * @api
 */
enum UserType: string
{
    case Regular = 'regular';
    case Service = 'service';
}
