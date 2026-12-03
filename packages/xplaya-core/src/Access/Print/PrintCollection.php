<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

/**
 * The records of a "many" relation, for `{% for linea in registro.lineas %}`.
 * Already loaded (and limited) when it is built.
 *
 * @implements \IteratorAggregate<int, PrintRecord>
 */
final class PrintCollection implements \IteratorAggregate, \Countable
{
    /** @param list<PrintRecord> $records */
    public function __construct(private readonly array $records)
    {
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->records);
    }

    public function count(): int
    {
        return count($this->records);
    }
}
