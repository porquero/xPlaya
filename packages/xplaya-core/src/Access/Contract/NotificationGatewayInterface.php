<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Notification\NotificationRow;
use Xplaya\Core\Access\Notification\PendingEmail;

/**
 * Storage of notices and of the e-mails that follow them. The only code that
 * writes the notice table; it shares the connection of the engine, so a notice
 * queued inside a save joins that save's transaction.
 *
 * @api
 */
interface NotificationGatewayInterface
{
    /**
     * @return bool false when a notice with this key already exists (the same
     *              rule firing again for the same save), so nothing was added
     */
    public function insert(
        string $id,
        string $userId,
        string $title,
        ?string $body,
        ?string $entityName,
        ?string $recordId,
        ?string $ruleId,
        string $idempotencyKey,
        bool $sendEmail,
    ): bool;

    /**
     * Of these ids, the ones that belong to an active, undeleted person who can
     * receive notices (a service credential cannot).
     *
     * @param array<int, string> $userIds
     * @return array<int, string>
     */
    public function receivingUserIds(array $userIds): array;

    /**
     * @param array<int, string> $teamIds
     * @return array<int, string>
     */
    public function userIdsInTeams(array $teamIds): array;

    /**
     * @param array<int, string> $roleIds
     * @return array<int, string>
     */
    public function userIdsInRoles(array $roleIds): array;

    /** @return array<int, NotificationRow> Newest first. */
    public function forUser(string $userId, bool $onlyUnread, int $limit, int $offset): array;

    public function countForUser(string $userId, bool $onlyUnread): int;

    /** @param ?array<int, string> $ids Null marks every unread notice of the person. */
    public function markRead(string $userId, ?array $ids): void;

    /** @return array<int, PendingEmail> Claimed for sending: nobody else gets them until the lock expires. */
    public function claimEmailsDue(int $limit, int $lockSeconds): array;

    public function markEmailSent(string $id): void;

    public function markEmailFailed(string $id, string $error, int $delaySeconds): void;

    public function markEmailDead(string $id, string $error): void;

    /** Deletes (soft) read notices older than this many days; returns how many. */
    public function purgeRead(int $days): int;
}
