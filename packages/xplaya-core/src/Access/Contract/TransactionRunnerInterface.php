<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Runs a piece of work as one transaction: all of its writes are confirmed
 * together, or none is. Called inside another transaction it nests (a
 * savepoint), so a failure undoes only its own part.
 */
interface TransactionRunnerInterface
{
    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function transactional(callable $operation): mixed;
}
