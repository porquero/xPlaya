<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** Saves the forms of the lead ads. Until it is configured they wait in the queue. */
final class LeadgenHandler implements ChannelEventHandlerInterface
{
    public function __construct(private readonly LeadImporter $importer)
    {
    }

    public function kind(): string
    {
        return IncomingEvent::KIND_LEADGEN;
    }

    public function isReady(): bool
    {
        return $this->importer->isReady();
    }

    public function handle(ChannelEvent $event): void
    {
        $this->importer->fromMeta((string) ($event->payload['leadgen_id'] ?? ''));
    }
}
