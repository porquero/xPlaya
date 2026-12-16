<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Migration;

/** One .sql file of the migrations folder, already read and split. */
final class MigrationFile
{
    /** @param list<string> $statements */
    public function __construct(
        public readonly string $name,
        public readonly string $checksum,
        public readonly array $statements,
    ) {
    }
}
