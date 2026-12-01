<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Xplaya\Core\Http\Controller\EntityCreatePageController;
use Xplaya\Core\Http\Controller\EntityEditPageController;
use Xplaya\Core\Security\Human\XplayaUser;

/**
 * Alta de usuarios por navegador (entities/User/new): la pantalla ofrece
 * tipo de usuario como lista, nace activo, exige contraseña a un usuario
 * Regular y guarda su hash.
 */
final class UserCreationScreenTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->reloadFixtures();

        $user = new XplayaUser('user-camila', 'Camila', 'camila@example.com', null, ['role-admin'], [], true);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function reloadFixtures(): void
    {
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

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

    /** @param array<string, mixed> $post */
    private function request(string $method = 'GET', array $post = []): Request
    {
        $container = self::getContainer();

        $request = Request::create('/entities/User/new', $method, $post);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);

        if ($method === 'POST') {
            $request->request->set('_csrf_token', $container->get(CsrfTokenManagerInterface::class)->getToken('xplaya_entity_create')->getValue());
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private function post(string $userType, string $password): array
    {
        return [
            'name' => 'Usuario Prueba',
            'email' => 'prueba.usuario@example.com',
            'userType' => $userType,
            'isActive' => '1',
            '_password' => $password,
            '_userExtrasPresent' => '1',
        ];
    }

    private function storedUser(): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM xplaya_user WHERE email = ? AND deleted = 0',
            ['prueba.usuario@example.com'],
        );
    }

    public function test_the_form_offers_user_type_as_a_list_and_starts_active(): void
    {
        $html = (string) self::getContainer()->get(EntityCreatePageController::class)('User', $this->request())->getContent();

        self::assertStringContainsString('<option value="regular" selected>', $html);
        self::assertStringContainsString('Servicio', $html);
        self::assertMatchesRegularExpression('/name="isActive"[^>]*checked/', $html);
        self::assertStringContainsString('Obligatoria para usuarios de tipo "Regular"', $html);
    }

    public function test_a_regular_user_without_a_password_is_rejected_and_not_created(): void
    {
        $response = self::getContainer()->get(EntityCreatePageController::class)('User', $this->request('POST', $this->post('regular', '')));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('necesita una contraseña', (string) $response->getContent());
        self::assertFalse($this->storedUser());
    }

    public function test_a_regular_user_with_a_password_is_created_active_with_a_hash(): void
    {
        $response = self::getContainer()->get(EntityCreatePageController::class)('User', $this->request('POST', $this->post('regular', 'clave-de-prueba-1')));

        self::assertInstanceOf(RedirectResponse::class, $response);
        $user = $this->storedUser();
        self::assertNotFalse($user);
        self::assertSame(1, (int) $user['is_active']);
        self::assertNotEmpty($user['password_hash']);
        self::assertNotSame('clave-de-prueba-1', $user['password_hash']);
    }

    public function test_a_service_user_does_not_need_a_password(): void
    {
        $response = self::getContainer()->get(EntityCreatePageController::class)('User', $this->request('POST', $this->post('service', '')));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertNotFalse($this->storedUser());
    }

    public function test_editing_only_the_roles_of_a_user_saves_them_and_reports_a_change(): void
    {
        $request = Request::create('/entities/User/user-matias/edit', 'POST', [
            'name' => 'Matias Contreras',
            'email' => 'matias.contreras@example.com',
            'userType' => 'regular',
            'isActive' => '1',
            '_userExtrasPresent' => '1',
            '_teamIds' => ['team-sales'],
            '_roleIds' => ['role-sales-rep', 'role-finance'],
        ]);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container = self::getContainer();
        $container->get('request_stack')->push($request);
        $request->request->set('_csrf_token', $container->get(CsrfTokenManagerInterface::class)->getToken('xplaya_entity_edit')->getValue());

        $response = $container->get(EntityEditPageController::class)('User', 'user-matias', $request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        $roles = $this->connection->fetchFirstColumn("SELECT role_id FROM xplaya_user_role WHERE user_id = 'user-matias' AND deleted = 0 ORDER BY role_id");
        self::assertSame(['role-finance', 'role-sales-rep'], $roles);
    }
}
