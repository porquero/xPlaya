<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Http\Controller\ActivityAdminPageController;
use Xplaya\Core\Security\Human\XplayaUser;

/**
 * La vista global de actividad (/admin/activity) renderizada llamando al
 * controlador con una petición real.
 */
final class ActivityAdminScreenTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        /** @var Connection $connection */
        $connection = $container->get('test.xplaya.connection');
        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);
            if ($file === 'schema.sql') {
                foreach ($connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            $sql = preg_replace('/--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $connection->executeStatement($statement);
            }
        }
        $container->get(EntityMetaProviderInterface::class)->invalidate();

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $dataAccess = $container->get(DataAccessInterface::class);
        $dataAccess->create('Account', ['name' => 'Cliente Uno'], $camila);
        $dataAccess->create('Task', ['name' => 'Revisar', 'status' => 'not_started'], $camila);

        $user = new XplayaUser('user-camila', 'Camila', 'camila@example.com', null, ['role-admin'], [], true);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function render(array $query = []): string
    {
        $controller = self::getContainer()->get(ActivityAdminPageController::class);

        return $controller(Request::create('/admin/activity', 'GET', $query))->getContent();
    }

    public function test_it_lists_the_activity_of_every_entity_with_the_record_name(): void
    {
        $html = $this->render();

        self::assertStringContainsString('Cliente Uno', $html);
        self::assertStringContainsString('Revisar', $html);
        self::assertStringContainsString('Camila', $html);
    }

    public function test_the_entity_filter_narrows_the_list(): void
    {
        $html = $this->render(['entity' => 'Account']);

        self::assertStringContainsString('Cliente Uno', $html);
        self::assertStringNotContainsString('Revisar', $html);
    }

    public function test_a_deleted_record_shows_its_id_marked_as_deleted(): void
    {
        $container = self::getContainer();
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $dataAccess = $container->get(DataAccessInterface::class);
        $id = $dataAccess->create('Account', ['name' => 'Se va'], $camila);
        $dataAccess->delete('Account', $id, $camila);

        $html = $this->render(['entity' => 'Account']);

        self::assertStringContainsString($id, $html);
        self::assertStringContainsString('Eliminado', $html);
        self::assertStringNotContainsString('/entities/Account/' . $id, $html);
    }

    public function test_an_unknown_filter_value_is_ignored(): void
    {
        $html = $this->render(['entity' => 'NoExiste', 'kind' => 'rara', 'page' => '-3']);

        self::assertStringContainsString('Cliente Uno', $html);
    }
}
