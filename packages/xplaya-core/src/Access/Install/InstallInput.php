<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Install;

use Xplaya\Core\Access\Meta\DateDisplayFormat;
use Xplaya\Core\Access\Meta\TimeDisplayFormat;

/** What a person has to tell the installer. Everything else is derived. */
final class InstallInput
{
    public const LOCALES = ['es_ES', 'en_US'];
    public const PASSWORD_MIN = 8;
    /** bcrypt ignores everything past this. */
    public const PASSWORD_MAX = 72;

    public function __construct(
        public readonly string $dbHost,
        public readonly string $dbPort,
        public readonly string $dbName,
        public readonly string $dbUser,
        public readonly string $dbPassword,
        public readonly string $adminName,
        public readonly string $adminEmail,
        public readonly string $adminPassword,
        public readonly string $locale,
        public readonly string $timeZone,
        public readonly string $dateFormat,
        public readonly string $timeFormat,
        public readonly string $currencyCode,
        public readonly string $currencyName,
        public readonly string $currencySymbol,
        public readonly string $appUrl = '',
        public readonly string $mailerDsn = '',
        public readonly string $mailFrom = '',
        /** A bcrypt hash made elsewhere, so the password itself never travels. */
        public readonly string $adminPasswordHash = '',
    ) {
    }

    /** @param array<string, mixed> $data Keys named like the properties. */
    public static function fromArray(array $data): self
    {
        $text = static fn (string $key, string $default = ''): string => is_string($data[$key] ?? null) && trim($data[$key]) !== ''
            ? trim($data[$key])
            : $default;
        // Passwords keep their spaces.
        $secret = static fn (string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';

        return new self(
            $text('dbHost', '127.0.0.1'),
            $text('dbPort', '3306'),
            $text('dbName'),
            $text('dbUser'),
            $secret('dbPassword'),
            $text('adminName'),
            strtolower($text('adminEmail')),
            $secret('adminPassword'),
            $text('locale', 'es_ES'),
            $text('timeZone'),
            $text('dateFormat', 'dmy'),
            $text('timeFormat', '24h'),
            strtoupper($text('currencyCode')),
            $text('currencyName'),
            $text('currencySymbol'),
            rtrim($text('appUrl'), '/'),
            $text('mailerDsn'),
            $text('mailFrom'),
            $text('adminPasswordHash'),
        );
    }

    /** @return array<string, string> Property name => error code; empty when everything is fine. */
    public function errors(): array
    {
        $errors = [];
        $required = ['dbName', 'dbUser', 'adminName', 'adminEmail', 'adminPassword', 'timeZone', 'currencyCode', 'currencyName', 'currencySymbol'];
        if ($this->adminPasswordHash !== '') {
            $required = array_values(array_diff($required, ['adminPassword']));
        }
        foreach ($required as $field) {
            if ($this->{$field} === '') {
                $errors[$field] = 'required';
            }
        }

        $check = static function (string $field, bool $valid) use (&$errors): void {
            if (!$valid) {
                $errors[$field] ??= 'invalid';
            }
        };

        // These end up inside the database URL or a quoted line of .env.local.
        $check('dbHost', preg_match('/^[A-Za-z0-9._-]+$/D', $this->dbHost) === 1);
        $check('dbPort', ctype_digit($this->dbPort) && (int) $this->dbPort > 0 && (int) $this->dbPort < 65536);
        $check('dbName', preg_match('/^[A-Za-z0-9_$-]{1,64}$/D', $this->dbName) === 1);
        $check('adminEmail', filter_var($this->adminEmail, FILTER_VALIDATE_EMAIL) !== false && strlen($this->adminEmail) <= 190);
        $check('adminName', mb_strlen($this->adminName) <= 150);
        $check('locale', in_array($this->locale, self::LOCALES, true));
        $check('timeZone', in_array($this->timeZone, \DateTimeZone::listIdentifiers(), true));
        $check('dateFormat', DateDisplayFormat::tryFrom($this->dateFormat) !== null);
        $check('timeFormat', TimeDisplayFormat::tryFrom($this->timeFormat) !== null);
        $check('currencyCode', preg_match('/^[A-Z]{3}$/D', $this->currencyCode) === 1);
        $check('currencyName', mb_strlen($this->currencyName) <= 255);
        $check('currencySymbol', mb_strlen($this->currencySymbol) <= 10);
        $check('appUrl', $this->appUrl === '' || preg_match('#^https?://[^\s\'"]+$#D', $this->appUrl) === 1);
        $check('mailerDsn', preg_match('/[\'\r\n]/', $this->mailerDsn) !== 1);
        $check('mailFrom', $this->mailFrom === '' || filter_var($this->mailFrom, FILTER_VALIDATE_EMAIL) !== false || $this->mailFrom === 'xplaya@localhost');

        $length = strlen($this->adminPassword);
        if ($length > 0 && ($length < self::PASSWORD_MIN || $length > self::PASSWORD_MAX)) {
            $errors['adminPassword'] = 'password_length';
        }

        if ($this->adminPasswordHash !== '' && preg_match('#^\$2y\$\d{2}\$[./A-Za-z0-9]{53}$#D', $this->adminPasswordHash) !== 1) {
            $errors['adminPassword'] = 'invalid';
        }

        return $errors;
    }
}
