<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Notification;

use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\NotificationGatewayInterface;

/**
 * Puts a notice in the inbox of each recipient, and queues their e-mail when
 * asked. Called by the `notify` rule action, so it runs inside the save that
 * fired the rule (an atomic rule rolls the notices back with it).
 *
 * The notice text is written by whoever wrote the rule, not by the reader's
 * permissions: an alert is delivered to people who may not be able to open the
 * record it is about. The link only works for those who can.
 *
 * @api
 */
final class Notifier
{
    public const MAX_RECIPIENTS = 200;

    public const MAX_TITLE = 190;

    public const MAX_BODY = 2000;

    public function __construct(
        private readonly NotificationGatewayInterface $notices,
        private readonly IdGeneratorInterface $ids,
    ) {
    }

    /**
     * @param array<int, string> $userIds
     * @param array<int, string> $teamIds
     * @param array<int, string> $roleIds
     * @param string $baseKey Identifies this firing of the rule; with a person it makes each notice unique
     * @return int How many people were notified
     */
    public function notify(
        array $userIds,
        array $teamIds,
        array $roleIds,
        string $title,
        ?string $body,
        ?string $entityName,
        ?string $recordId,
        ?string $ruleId,
        string $baseKey,
        bool $sendEmail,
    ): int {
        $everyone = array_merge($userIds, $this->notices->userIdsInTeams($teamIds), $this->notices->userIdsInRoles($roleIds));
        $recipients = $this->notices->receivingUserIds(array_values(array_unique(array_map('strval', $everyone))));

        if (count($recipients) > self::MAX_RECIPIENTS) {
            throw new \LogicException(sprintf('El aviso llegaría a %d personas; el máximo por aviso es %d.', count($recipients), self::MAX_RECIPIENTS));
        }

        $title = mb_substr(trim($title), 0, self::MAX_TITLE);
        if ($title === '') {
            throw new \LogicException('El aviso no tiene título.');
        }
        $body = $body === null || trim($body) === '' ? null : mb_substr(trim($body), 0, self::MAX_BODY);

        $added = 0;
        foreach ($recipients as $userId) {
            $added += $this->notices->insert(
                $this->ids->generate(),
                $userId,
                $title,
                $body,
                $entityName,
                $recordId,
                $ruleId,
                hash('sha256', $baseKey . '|' . $userId),
                $sendEmail,
            ) ? 1 : 0;
        }

        return $added;
    }
}
