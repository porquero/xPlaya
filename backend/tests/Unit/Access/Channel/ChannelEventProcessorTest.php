<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Channel;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Channel\ChannelEvent;
use Xplaya\Core\Access\Channel\ChannelEventFailedException;
use Xplaya\Core\Access\Channel\ChannelEventHandlerInterface;
use Xplaya\Core\Access\Channel\ChannelEventProcessor;
use Xplaya\Core\Access\Channel\IncomingEvent;

final class ChannelEventProcessorTest extends TestCase
{
    private InMemoryChannelGateway $gateway;

    protected function setUp(): void
    {
        $this->gateway = new InMemoryChannelGateway();
        $this->gateway->enqueue('e1', new IncomingEvent('leadgen', 'page', 'leadgen:1', 'lead:1', 0, ['leadgen_id' => '1']));
    }

    private function handler(?\Throwable $failure = null): ChannelEventHandlerInterface
    {
        return new class($failure) implements ChannelEventHandlerInterface {
            public function __construct(private readonly ?\Throwable $failure)
            {
            }

            public function kind(): string
            {
                return 'leadgen';
            }

            public function isReady(): bool
            {
                return true;
            }

            public function handle(ChannelEvent $event): void
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }
            }
        };
    }

    public function testHandledEventIsDone(): void
    {
        $report = (new ChannelEventProcessor($this->gateway, [$this->handler()]))->processDue();

        self::assertSame(1, $report['done']);
        self::assertSame('done', $this->gateway->events['e1']['status']);
    }

    public function testTemporaryFailureIsRetried(): void
    {
        (new ChannelEventProcessor($this->gateway, [$this->handler(new ChannelEventFailedException('Meta no responde.'))]))->processDue();

        self::assertSame('failed', $this->gateway->events['e1']['status']);
        self::assertSame(60, $this->gateway->events['e1']['delay']);
    }

    public function testPermanentFailureIsDropped(): void
    {
        (new ChannelEventProcessor($this->gateway, [$this->handler(new ChannelEventFailedException('Sin acceso.', true))]))->processDue();

        self::assertSame('dead', $this->gateway->events['e1']['status']);
    }

    public function testUnexpectedMessagesAreNotStored(): void
    {
        (new ChannelEventProcessor($this->gateway, [$this->handler(new \RuntimeException('texto del cliente'))]))->processDue();

        self::assertSame('Error inesperado (RuntimeException).', $this->gateway->events['e1']['error']);
    }

    public function testDisabledOrUnhandledEventsStayQueued(): void
    {
        (new ChannelEventProcessor($this->gateway))->processDue();
        $this->gateway->enabled = false;
        (new ChannelEventProcessor($this->gateway, [$this->handler()]))->processDue();

        self::assertSame('pending', $this->gateway->events['e1']['status']);
        self::assertSame(0, $this->gateway->events['e1']['attempts']);
    }
}
