<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * When a rule runs relative to the save that triggered it.
 *
 * Atomic: inside the transaction of the save. If an action fails, the save
 * fails with it and nothing is written - the data never ends up half done.
 *
 * Eventual: right after the save is confirmed. The saved record stays even if
 * an action fails; the failure is logged and can be retried.
 */
enum AutomationMode: string
{
    case Atomic = 'atomic';
    case Eventual = 'eventual';
}
