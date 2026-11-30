<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * A rule's "reject" action ran: the save is refused on purpose, and the
 * message is meant to be read by the person who saved.
 */
final class RuleRejectedException extends \LogicException
{
}
