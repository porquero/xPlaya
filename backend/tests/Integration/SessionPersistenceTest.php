<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Access\Migration\SqlStatementSplitter;

/**
 * La sesión termina solo cuando la persona la cierra o cuando un administrador
 * la cierra: si se pierde la sesión de PHP, la cookie persistente la recupera
 * y sirve en todas las pantallas.
 */
final class SessionPersistenceTest extends KernelTestCase
{
    private const PASSWORD = 'clave-de-prueba';

    protected function setUp(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get('test.xplaya.connection');
        $this->reloadFixtures($connection);

        $connection->executeStatement(
            'UPDATE xplaya_user SET password_hash = ? WHERE id = ?',
            [password_hash(self::PASSWORD, PASSWORD_BCRYPT), 'user-camila']
        );
    }

    private function reloadFixtures(Connection $connection): void
    {
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

            if ($file === 'schema.sql') {
                foreach ($connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }

            foreach ((new SqlStatementSplitter())->split($sql) as $statement) {
                $connection->executeStatement($statement);
            }
        }
    }

    public function test_the_remembered_login_opens_pages_until_an_administrator_closes_it(): void
    {
        $email = self::getContainer()->get('test.xplaya.connection')
            ->fetchOne('SELECT email FROM xplaya_user WHERE id = ?', ['user-camila']);

        $page = $this->send(Request::create('/login'));
        self::assertSame(1, preg_match('/name="_csrf_token"\s+value="([^"]+)"/', (string) $page->getContent(), $token));

        $login = $this->send(Request::create('/login', 'POST', [
            'email' => $email,
            'password' => self::PASSWORD,
            '_csrf_token' => $token[1],
        ], $this->cookies($page)));

        $remember = array_filter(
            $this->cookies($login),
            static fn (string $name): bool => str_starts_with($name, 'XPREMEMBER_'),
            ARRAY_FILTER_USE_KEY
        );
        self::assertCount(1, $remember, 'el login deja la cookie persistente');

        // Sin la cookie de sesión: solo queda la persistente.
        $returning = $this->send(Request::create('/notifications', 'GET', [], $remember));
        self::assertSame(200, $returning->getStatusCode());

        self::assertTrue(self::getContainer()->get(HumanUserGatewayInterface::class)->closeSessions('user-camila'));

        $closed = $this->send(Request::create('/notifications', 'GET', [], $remember));
        self::assertTrue($closed->isRedirect(), 'tras cerrar las sesiones se pide iniciar sesión');
        self::assertStringContainsString('/login', (string) $closed->headers->get('Location'));
    }

    private function send(Request $request): Response
    {
        $kernel = self::$kernel;
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    /** @return array<string, string> */
    private function cookies(Response $response): array
    {
        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            \assert($cookie instanceof Cookie);
            $cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $cookies;
    }
}
