<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Xplaya\Core\Access\Channel\ChannelEventProcessor;
use Xplaya\Core\Access\Channel\ChannelInbox;

/**
 * Once Meta has its answer, processes right away what the webhook queued
 * instead of waiting for the next cron pass. A failure here is harmless: the
 * event stays in the queue.
 */
final class ProcessChannelEventsListener implements EventSubscriberInterface
{
    /** Seconds this listener may spend; whatever is left waits for the cron. */
    private const BUDGET_SECONDS = 20;

    public function __construct(
        private readonly ChannelInbox $inbox,
        private readonly ChannelEventProcessor $processor,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => ['onTerminate', -10]];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if (!$this->inbox->takeQueuedFlag()) {
            return;
        }

        try {
            $this->processor->processDue(self::BUDGET_SECONDS);
        } catch (\Throwable) {
            // The events are still queued; the cron takes them.
        }
    }
}
