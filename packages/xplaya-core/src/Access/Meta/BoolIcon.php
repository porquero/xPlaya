<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Icon that stands for a yes/no field on screen (off / on) instead of the
 * checkbox. Presentation only: the stored value is the same yes/no.
 */
enum BoolIcon: string
{
    case Star = 'star';
    case Heart = 'heart';
    case Flag = 'flag';
    case Bookmark = 'bookmark';
}
