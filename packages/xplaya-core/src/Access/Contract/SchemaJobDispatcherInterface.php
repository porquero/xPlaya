<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * The one seam through which Admin\SchemaSynchronizer reaches the async
 * machinery without importing a single Symfony class (docs/10 §8,
 * CLAUDE.md regla 13). The real implementation, in
 * Infrastructure/Messenger/, wraps Symfony Messenger's
 * MessageBusInterface - this interface exists so that fact never has to
 * leak into Admin/.
 */
interface SchemaJobDispatcherInterface
{
    public function dispatchBackfillBatch(string $jobId): void;
}
