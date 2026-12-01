<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Xplaya\Core\Http\Menu\MenuNode;
use Xplaya\Core\Security\Human\XplayaUser;

/**
 * El menú muestra solo lo que la persona puede leer: una entidad sin
 * acceso de lectura no se ofrece y un grupo sin nada que mostrar se oculta.
 */
final class MenuByPermissionsTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get('test.xplaya.connection');

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = (string) file_get_contents($database . '/' . $file);
            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            $sql = preg_replace('/--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
    }

    /** @param list<string> $roles */
    private function menuFor(array $roles, bool $isAdmin): array
    {
        $container = self::getContainer();
        $user = new XplayaUser('user-x', 'X', 'x@example.com', null, $roles, [], $isAdmin);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $container->get('request_stack')->push(Request::create('/'));

        return $container->get('test.xplaya.menu_builder')->build();
    }

    /** @return list<string> */
    private function labels(array $nodes): array
    {
        return array_map(static fn (MenuNode $node): string => $node->label, $nodes);
    }

    public function test_a_finance_analyst_sees_only_what_the_role_can_read(): void
    {
        // role-finance solo lee Account y Task (seed): sin Contactos ni administración.
        $labels = $this->labels($this->menuFor(['role-finance'], false));

        self::assertContains('Cuentas', $labels);
        self::assertContains('Tareas', $labels);
        self::assertNotContains('Contactos', $labels);
        self::assertNotContains('Administración', $labels);
    }

    public function test_a_user_without_roles_sees_no_entities(): void
    {
        $labels = $this->labels($this->menuFor([], false));

        self::assertNotContains('Cuentas', $labels);
        self::assertNotContains('Tareas', $labels);
    }

    public function test_an_administrator_sees_the_administration_group(): void
    {
        $labels = $this->labels($this->menuFor(['role-admin'], true));

        self::assertContains('Administración', $labels);
        self::assertContains('Cuentas', $labels);
    }
}
