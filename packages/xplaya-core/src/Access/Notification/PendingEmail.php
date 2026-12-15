<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Notification;

/**
 * A notice whose e-mail is due to go out, with where it goes.
 *
 * @api
 */
final class PendingEmail
{
    public function __construct(
        public readonly string $id,
        public readonly string $toAddress,
        public readonly string $toName,
        public readonly string $title,
        public readonly ?string $body,
        public readonly ?string $entityName,
        public readonly ?string $recordId,
        public readonly int $attempts,
    ) {
    }
}
