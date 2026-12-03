<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

/** There is no active template with that id for that entity, or no record the actor can read. */
final class PrintTemplateNotFoundException extends PrintException
{
}
