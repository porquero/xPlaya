<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Messenger;

/**
 * One batch of a field type-change backfill (docs/10 §8). Deliberately
 * carries only the job id - everything else (table, columns, type, the
 * cursor) is read fresh from xplaya_schema_job/xplaya_field_definition
 * when the handler runs, so a message sitting in a transport is never
 * stale about what it is doing.
 */
final class BackfillFieldBatchMessage
{
    public function __construct(
        public readonly string $jobId,
    ) {
    }
}
