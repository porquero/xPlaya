<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation\Support;

use Xplaya\Core\Access\Contract\TransactionRunnerInterface;

/** Runs the work straight away, counting how many times it was asked to open a transaction. */
final class CountingTransactions implements TransactionRunnerInterface
{
    public int $opened = 0;

    public function transactional(callable $operation): mixed
    {
        ++$this->opened;

        return $operation();
    }
}
