<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Messenger;

use Symfony\Component\Messenger\MessageBusInterface;
use Xplaya\Core\Access\Contract\SchemaJobDispatcherInterface;

/**
 * The real Symfony Messenger dispatch behind SchemaJobDispatcherInterface
 * (docs/10 §8). Only used for the *first* batch of a job -
 * BackfillFieldBatchHandler dispatches every batch after that directly,
 * since it already lives in Infrastructure/ and has no reason to go
 * through Admin/ again.
 */
final class MessengerSchemaJobDispatcher implements SchemaJobDispatcherInterface
{
    public function __construct(
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function dispatchBackfillBatch(string $jobId): void
    {
        $this->bus->dispatch(new BackfillFieldBatchMessage($jobId));
    }
}
