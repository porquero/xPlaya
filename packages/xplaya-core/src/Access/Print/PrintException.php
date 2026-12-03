<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

/** Base of everything that can go wrong while printing; the message is meant to be shown to the person who asked. */
class PrintException extends \RuntimeException
{
}
