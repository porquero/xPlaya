<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Mail;

use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Xplaya\Core\Access\Contract\MailSenderInterface;

/**
 * Sends plain e-mails through Symfony Mailer. The transport (SMTP server and
 * credentials) is the MAILER_DSN of the instance; the sender address is
 * MAILER_FROM.
 */
final class SymfonyMailSender implements MailSenderInterface
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly string $fromAddress,
        private readonly string $fromName = 'xPlaya',
    ) {
    }

    public function send(string $toAddress, string $toName, string $subject, string $text): void
    {
        try {
            $this->mailer->send(
                (new Email())
                    ->from(new Address($this->fromAddress, $this->fromName))
                    ->to(new Address($toAddress, $toName))
                    ->subject($subject)
                    ->text($text),
            );
        } catch (\Throwable $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }
}
