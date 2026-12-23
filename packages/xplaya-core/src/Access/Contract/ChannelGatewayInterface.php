<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Channel\ChannelEvent;
use Xplaya\Core\Access\Channel\ChannelEventRow;
use Xplaya\Core\Access\Channel\ChannelSettings;
use Xplaya\Core\Access\Channel\IncomingEvent;

/** Settings and event queue of the Meta channels. */
interface ChannelGatewayInterface
{
    public function settings(): ChannelSettings;

    /** A null secret keeps the stored one. */
    public function saveSettings(bool $enabled, string $graphVersion, ?string $encryptedAppSecret, ?string $encryptedPageToken): void;

    public function saveVerifyToken(string $token): void;

    public function encryptedAppSecret(): ?string;

    public function encryptedPageToken(): ?string;

    /** @return array<mixed> the destination and mapping, empty if never saved */
    public function leadConfig(): array;

    /** @param array<string, mixed> $config */
    public function saveLeadConfig(array $config): void;

    /** Empties that person's queued events; what had not been processed never will be. */
    public function eraseEvents(string $personKey): void;

    /** @return int finished events older than that, emptied */
    public function purgeEvents(int $olderThanDays): int;

    /** @return array<mixed> the automatic agent, empty if never saved */
    public function agentConfig(): array;

    /** @param array<string, mixed> $config */
    public function saveAgentConfig(array $config): void;

    /** @return array<string, string> active service credentials, id => name */
    public function serviceUsers(): array;

    /** @return bool false if that event had already arrived */
    public function enqueue(string $id, IncomingEvent $event): bool;

    /**
     * Claims due events of those kinds for this run. Never two of the same
     * person at once, and a person's events come in the order they happened.
     *
     * @param list<string> $kinds
     * @return list<ChannelEvent> each one with this attempt already counted
     */
    public function claimDue(array $kinds, int $limit, int $lockSeconds): array;

    public function markDone(string $id): void;

    public function markFailed(string $id, string $error, int $delaySeconds): void;

    public function markDead(string $id, string $error): void;

    /** Gives back a claimed event that was not attempted. */
    public function release(string $id): void;

    /** @return list<ChannelEventRow> newest first */
    public function recentEvents(int $limit): array;

    /** Puts a failed or discarded event back in the queue with its attempts at zero. */
    public function requeue(string $id): bool;
}
