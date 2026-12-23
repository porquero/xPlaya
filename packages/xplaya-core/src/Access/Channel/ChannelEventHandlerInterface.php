<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/**
 * Processes one kind of event. A kind nobody handles stays in the queue, so it
 * is processed as soon as something that handles it exists.
 */
interface ChannelEventHandlerInterface
{
    public function kind(): string;

    /** False while it is not configured: its events wait instead of failing. */
    public function isReady(): bool;

    /** @throws ChannelEventFailedException */
    public function handle(ChannelEvent $event): void;
}
