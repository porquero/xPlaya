<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

use Xplaya\Core\Access\Contract\ChannelGatewayInterface;

/**
 * Takes the due events from the queue and hands each one to the handler of its
 * kind, retrying with a growing delay. While the module is disabled nothing is
 * processed.
 */
final class ChannelEventProcessor
{
    /** Seconds to wait after the 1st, 2nd... failed attempt. */
    public const RETRY_DELAYS = [60, 300, 900, 3600, 21600];

    public const MAX_ATTEMPTS = 6;

    private const BATCH = 10;

    private const CLAIM_SECONDS = 180;

    /** @var array<string, ChannelEventHandlerInterface> */
    private array $handlers = [];

    /** @param iterable<ChannelEventHandlerInterface> $handlers */
    public function __construct(
        private readonly ChannelGatewayInterface $gateway,
        iterable $handlers = [],
    ) {
        foreach ($handlers as $handler) {
            $this->handlers[$handler->kind()] = $handler;
        }
    }

    /** @return array{done: int, retried: int, dead: int} */
    public function processDue(int $budgetSeconds = 50): array
    {
        $report = ['done' => 0, 'retried' => 0, 'dead' => 0];
        if ($this->handlers === [] || !$this->gateway->settings()->enabled) {
            return $report;
        }
        $kinds = array_keys(array_filter($this->handlers, static fn (ChannelEventHandlerInterface $handler): bool => $handler->isReady()));
        if ($kinds === []) {
            return $report;
        }

        $deadline = microtime(true) + $budgetSeconds;
        do {
            $batch = $this->gateway->claimDue($kinds, self::BATCH, self::CLAIM_SECONDS);
            foreach ($batch as $event) {
                if (microtime(true) >= $deadline) {
                    $this->gateway->release($event->id);
                    continue;
                }
                $report[$this->process($event)]++;
            }
        } while ($batch !== [] && microtime(true) < $deadline);

        return $report;
    }

    /** @return 'done'|'retried'|'dead' */
    private function process(ChannelEvent $event): string
    {
        try {
            $this->handlers[$event->kind]->handle($event);
        } catch (\Throwable $e) {
            // Only our own messages are stored: any other one could carry content or a token.
            $ours = $e instanceof ChannelEventFailedException;
            $reason = $ours ? $e->getMessage() : sprintf('Error inesperado (%s).', (new \ReflectionClass($e))->getShortName());

            if (($ours && $e->permanent) || $event->attempts >= self::MAX_ATTEMPTS) {
                $this->gateway->markDead($event->id, $reason);

                return 'dead';
            }
            $this->gateway->markFailed($event->id, $reason, self::RETRY_DELAYS[min($event->attempts, count(self::RETRY_DELAYS)) - 1]);

            return 'retried';
        }

        $this->gateway->markDone($event->id);

        return 'done';
    }
}
