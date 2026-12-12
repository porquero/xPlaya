<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure;

use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Xplaya\Core\Infrastructure\Persistence\DatabaseUrlEnvProcessor;

final class DatabaseUrlEnvProcessorTest extends TestCase
{
    public function test_a_password_with_reserved_characters_parses_back_to_itself(): void
    {
        foreach (['sZ9~#1HbOIR}[WlP', 'a@b:c/d?e', 'p%ss', 'simple123'] as $password) {
            $url = DatabaseUrlEnvProcessor::normalize("mysql://usr_x:{$password}@localhost:3306/mi_base?serverVersion=10.6&charset=utf8mb4");
            $parsed = (new DsnParser(['mysql' => 'pdo_mysql']))->parse($url);

            self::assertSame($password, $parsed['password'], $url);
            self::assertSame('usr_x', $parsed['user']);
            self::assertSame('localhost', $parsed['host']);
            self::assertSame('mi_base', $parsed['dbname']);
        }
    }

    public function test_an_already_escaped_password_is_left_alone(): void
    {
        $url = 'mysql://u:abc%23d%7D@localhost/db';

        self::assertSame($url, DatabaseUrlEnvProcessor::normalize($url));
    }

    public function test_a_url_without_credentials_is_untouched(): void
    {
        self::assertSame('mysql://localhost/db', DatabaseUrlEnvProcessor::normalize('mysql://localhost/db'));
    }
}
