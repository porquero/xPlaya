<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Install;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Install\InstallInput;
use Xplaya\Core\Access\Install\InstallState;

final class InstallInputTest extends TestCase
{
    private const VALID = [
        'dbName' => 'crm', 'dbUser' => 'crm', 'dbPassword' => 'p#ss %word',
        'adminName' => 'Ana', 'adminEmail' => 'Ana@Example.org', 'adminPassword' => 'una-clave-larga',
        'timeZone' => 'America/Santiago', 'currencyCode' => 'clp', 'currencyName' => 'Peso', 'currencySymbol' => '$',
    ];

    public function test_complete_data_has_no_errors_and_is_normalised(): void
    {
        $input = InstallInput::fromArray(self::VALID);

        self::assertSame([], $input->errors());
        self::assertSame('ana@example.org', $input->adminEmail);
        self::assertSame('CLP', $input->currencyCode);
        self::assertSame('127.0.0.1', $input->dbHost);
    }

    public function test_reports_each_wrong_field(): void
    {
        $errors = InstallInput::fromArray([
            'dbHost' => 'host; drop', 'adminPassword' => 'corta', 'timeZone' => 'Marte/Base',
            'mailerDsn' => "smtp://a'b",
        ] + self::VALID)->errors();

        self::assertSame(
            ['adminPassword' => 'password_length', 'dbHost' => 'invalid', 'mailerDsn' => 'invalid', 'timeZone' => 'invalid'],
            self::sorted($errors),
        );
        self::assertSame('required', InstallInput::fromArray([])->errors()['dbName']);
    }

    public function test_only_the_shipped_examples_count_as_not_configured(): void
    {
        self::assertFalse(InstallState::isConfigured(null));
        self::assertFalse(InstallState::isConfigured('mysql://USUARIO:CLAVE@127.0.0.1:3306/BASEDATOS'));
        self::assertTrue(InstallState::isConfigured('mysql://crm:x@127.0.0.1:3306/crm'));
    }

    /**
     * @param array<string, string> $errors
     *
     * @return array<string, string>
     */
    private static function sorted(array $errors): array
    {
        ksort($errors);

        return $errors;
    }
}
