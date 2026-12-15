<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Sends one plain e-mail. Throws when the message could not be handed over.
 *
 * @api
 */
interface MailSenderInterface
{
    /** @throws \RuntimeException */
    public function send(string $toAddress, string $toName, string $subject, string $text): void;
}
