<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Permission;

enum UserType: string
{
    case Regular = 'regular';
    case Service = 'service';
}
