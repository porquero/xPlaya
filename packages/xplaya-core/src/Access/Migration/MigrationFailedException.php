<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Migration;

/**
 * A migration could not be run. MariaDB cannot undo DDL, so the statements
 * before the one that failed may already be applied: the message says which
 * one failed so the administrator can finish the file by hand.
 */
final class MigrationFailedException extends \RuntimeException
{
}
