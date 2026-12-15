<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Notification;

/**
 * One notice in a person's inbox.
 *
 * @api
 */
final class NotificationRow
{
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly ?string $body,
        public readonly ?string $entityName,
        public readonly ?string $recordId,
        public readonly bool $read,
        public readonly string $createdAt,
    ) {
    }
}
