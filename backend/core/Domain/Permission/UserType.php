<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Permission;

enum UserType: string
{
    case Regular = 'regular';
    case Service = 'service';
}
