<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Password;

use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Access\Contract\MailSenderInterface;
use Xplaya\Core\Access\Contract\PasswordResetGatewayInterface;
use Xplaya\Core\Access\Install\InstallInput;

/**
 * "I forgot my password": sends a single-use link to the address of the
 * account. Asking never says whether the address has an account.
 */
final class PasswordRecovery
{
    private const LIFETIME_SECONDS = 3600;
    private const SECONDS_BETWEEN_LINKS = 120;

    public function __construct(
        private readonly HumanUserGatewayInterface $users,
        private readonly PasswordResetGatewayInterface $resets,
        private readonly MailSenderInterface $mail,
    ) {
    }

    /** @param \Closure(string): string $linkFor Builds the absolute address for a token. */
    public function request(string $email, \Closure $linkFor, string $subject, string $text): void
    {
        $email = trim($email);
        $userId = $email === '' ? null : $this->users->findIdByEmail($email);
        if ($userId === null || $this->resets->issuedSince($userId, self::SECONDS_BETWEEN_LINKS)) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $this->resets->issue($userId, hash('sha256', $token), self::LIFETIME_SECONDS);
        $this->mail->send($email, $email, $subject, $text . "\n\n" . $linkFor($token));
    }

    public function isValid(string $token): bool
    {
        return $this->resets->userFor(hash('sha256', $token)) !== null;
    }

    /** @return 'done'|'expired'|'password_length' */
    public function reset(string $token, string $password): string
    {
        $length = strlen($password);
        if ($length < InstallInput::PASSWORD_MIN || $length > InstallInput::PASSWORD_MAX) {
            return 'password_length';
        }

        $hash = hash('sha256', $token);
        $userId = $this->resets->userFor($hash);
        if ($userId === null || !$this->resets->consume($hash)) {
            return 'expired';
        }
        $this->users->updatePasswordHash($userId, password_hash($password, PASSWORD_BCRYPT));

        return 'done';
    }
}
