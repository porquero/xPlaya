<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Notification;

use Xplaya\Core\Access\Contract\MailSenderInterface;
use Xplaya\Core\Access\Contract\NotificationGatewayInterface;
use Xplaya\Core\Access\Trial\TrialMode;

/**
 * Sends the e-mail of notices that asked for one. Failures are retried with a
 * growing wait and given up on after the last wait, so a broken mail server
 * never loses a notice (it stays in the inbox) and never blocks a save.
 *
 * @api
 */
final class EmailDispatcher
{
    /** Seconds to wait after the 1st, 2nd... failed attempt. The attempt after the last wait is the final one. */
    private const DELAYS = [60, 300, 900, 3600, 21600];

    public function __construct(
        private readonly NotificationGatewayInterface $notices,
        private readonly MailSenderInterface $mail,
        private readonly string $baseUrl = '',
        private readonly ?TrialMode $trial = null,
    ) {
    }

    /** @return array{sent: int, retry: int, dead: int} */
    public function dispatch(int $limit = 50): array
    {
        $report = ['sent' => 0, 'retry' => 0, 'dead' => 0];

        foreach ($this->notices->claimEmailsDue($limit, 120) as $email) {
            if ($this->trial !== null && !$this->trial->allowsEmail()) {
                $this->notices->markEmailDead($email->id, 'Límite diario de correos de la prueba gratuita.');
                ++$report['dead'];
                continue;
            }

            try {
                $this->mail->send($email->toAddress, $email->toName, $email->title, $this->textOf($email));
                $this->notices->markEmailSent($email->id);
                ++$report['sent'];
            } catch (\Throwable $e) {
                $delay = self::DELAYS[$email->attempts - 1] ?? null;
                $error = mb_substr($e->getMessage(), 0, 500);
                if ($delay === null) {
                    $this->notices->markEmailDead($email->id, $error);
                    ++$report['dead'];
                } else {
                    $this->notices->markEmailFailed($email->id, $error, $delay);
                    ++$report['retry'];
                }
            }
        }

        return $report;
    }

    private function textOf(PendingEmail $email): string
    {
        $text = $email->body ?? '';
        if ($this->baseUrl !== '' && $email->entityName !== null && $email->recordId !== null) {
            $text .= ($text === '' ? '' : "\n\n") . rtrim($this->baseUrl, '/') . '/entities/' . rawurlencode($email->entityName) . '/' . rawurlencode($email->recordId);
        }

        return $text === '' ? $email->title : $text;
    }
}
