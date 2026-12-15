<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Xplaya\Core\Access\Connector\ConnectorOutbox;
use Xplaya\Core\Access\Connector\OutboundDispatcher;

/**
 * Once the response of a request has gone out, sends right away the calls to
 * external systems that the request queued, instead of leaving them for the
 * next cron pass. The person who saved never waits for it, and a failure here
 * is harmless: the call stays in the queue and the cron retries it.
 *
 * By this point the save has either committed (the calls exist) or rolled
 * back (they never did), so nothing is ever sent for a save that did not happen.
 */
final class SendQueuedCallsListener implements EventSubscriberInterface
{
    /** Seconds this listener may spend; whatever is left waits for the cron. */
    private const BUDGET_SECONDS = 8;

    public function __construct(
        private readonly ConnectorOutbox $outbox,
        private readonly OutboundDispatcher $dispatcher,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => ['onTerminate', -10]];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if (!$this->outbox->takeQueuedFlag()) {
            return;
        }

        try {
            $this->dispatcher->dispatchDue(self::BUDGET_SECONDS);
        } catch (\Throwable) {
            // The calls are still queued; the cron sends them.
        }
    }
}
