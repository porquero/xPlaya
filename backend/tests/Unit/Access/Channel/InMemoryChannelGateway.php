<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Channel;

use Xplaya\Core\Access\Channel\ChannelEvent;
use Xplaya\Core\Access\Channel\ChannelSettings;
use Xplaya\Core\Access\Channel\IncomingEvent;
use Xplaya\Core\Access\Contract\ChannelGatewayInterface;

final class InMemoryChannelGateway implements ChannelGatewayInterface
{
    public bool $enabled = true;
    public string $verifyToken = 'token-de-prueba';
    public string $graphVersion = ChannelSettings::DEFAULT_GRAPH_VERSION;
    public ?string $appSecret = null;
    public ?string $pageToken = null;

    /** @var array<string, array{event: IncomingEvent, status: string, attempts: int, error: ?string, delay: int}> */
    public array $events = [];

    public function settings(): ChannelSettings
    {
        return new ChannelSettings($this->enabled, $this->verifyToken, $this->appSecret !== null, $this->pageToken !== null, $this->graphVersion);
    }

    public function saveSettings(bool $enabled, string $graphVersion, ?string $encryptedAppSecret, ?string $encryptedPageToken): void
    {
        $this->enabled = $enabled;
        $this->graphVersion = $graphVersion;
        $this->appSecret = $encryptedAppSecret ?? $this->appSecret;
        $this->pageToken = $encryptedPageToken ?? $this->pageToken;
    }

    public function saveVerifyToken(string $token): void
    {
        $this->verifyToken = $token;
    }

    public function encryptedAppSecret(): ?string
    {
        return $this->appSecret;
    }

    public function encryptedPageToken(): ?string
    {
        return $this->pageToken;
    }

    /** @var array<mixed> */
    public array $leadConfig = [];

    /** @var array<string, string> */
    public array $serviceUsers = ['svc' => 'Canales'];

    public function leadConfig(): array
    {
        return $this->leadConfig;
    }

    public function saveLeadConfig(array $config): void
    {
        $this->leadConfig = $config;
    }

    public function serviceUsers(): array
    {
        return $this->serviceUsers;
    }

    public function enqueue(string $id, IncomingEvent $event): bool
    {
        foreach ($this->events as $stored) {
            if ($stored['event']->externalKey === $event->externalKey) {
                return false;
            }
        }
        $this->events[$id] = ['event' => $event, 'status' => 'pending', 'attempts' => 0, 'error' => null, 'delay' => 0];

        return true;
    }

    public function claimDue(array $kinds, int $limit, int $lockSeconds): array
    {
        $claimed = [];
        foreach ($this->events as $id => $stored) {
            if ($stored['status'] === 'pending' && in_array($stored['event']->kind, $kinds, true) && count($claimed) < $limit) {
                $this->events[$id]['status'] = 'processing';
                $this->events[$id]['attempts']++;
                $claimed[] = new ChannelEvent($id, $stored['event']->kind, $stored['event']->platform, $stored['event']->personKey, $stored['event']->payload, $this->events[$id]['attempts']);
            }
        }

        return $claimed;
    }

    public function markDone(string $id): void
    {
        $this->events[$id]['status'] = 'done';
    }

    public function markFailed(string $id, string $error, int $delaySeconds): void
    {
        $this->events[$id] = ['status' => 'failed', 'error' => $error, 'delay' => $delaySeconds] + $this->events[$id];
    }

    public function markDead(string $id, string $error): void
    {
        $this->events[$id] = ['status' => 'dead', 'error' => $error] + $this->events[$id];
    }

    public function release(string $id): void
    {
        $this->events[$id]['status'] = 'pending';
        $this->events[$id]['attempts']--;
    }

    public function recentEvents(int $limit): array
    {
        return [];
    }

    public function requeue(string $id): bool
    {
        return false;
    }

    /** @var array<mixed> */
    public array $agentConfig = [];

    public function agentConfig(): array
    {
        return $this->agentConfig;
    }

    public function saveAgentConfig(array $config): void
    {
        $this->agentConfig = $config;
    }

    /** @var list<string> */
    public array $erasedPeople = [];

    public function eraseEvents(string $personKey): void
    {
        $this->erasedPeople[] = $personKey;
    }

    public function purgeEvents(int $olderThanDays): int
    {
        return 0;
    }
}
