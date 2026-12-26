<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Http\Controller\EntityExportController;
use Xplaya\Core\Security\Human\HumanUserProvider;

/** The CSV export shows file names, never the stored ids. */
final class FileExportTest extends KernelTestCase
{
    public function test_single_and_multiple_files_are_exported_by_name(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        /** @var Connection $connection */
        $connection = $container->get('test.xplaya.connection');

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);
            if ($file === 'schema.sql') {
                foreach ($connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            foreach ((new \Xplaya\Core\Access\Migration\SqlStatementSplitter())->split($sql) as $statement) {
                $connection->executeStatement($statement);
            }
        }
        $connection->executeStatement("INSERT INTO xplaya_role_permission_global (role_id, permission, value) VALUES ('role-admin', 'export', 'yes')");

        $synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $synchronizer->createEntity('Contrato', 'contrato');
        $synchronizer->addField('Contrato', 'documento', 'documento', FieldType::File, nullable: true);
        $synchronizer->addField('Contrato', 'anexos', 'anexos', FieldType::Files, nullable: true);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $uploads = $container->get('test.xplaya.file_uploads');
        $ids = [];
        foreach (['documento' => 'firmado.txt', 'anexos' => 'plano.txt', 'anexos ' => 'acta.txt'] as $field => $name) {
            $path = tempnam(sys_get_temp_dir(), 'xpf');
            file_put_contents($path, $name);
            $ids[] = $uploads->upload('Contrato', null, trim($field), $name, $path, $camila);
        }
        $container->get(DataAccessInterface::class)->create('Contrato', ['name' => 'C1', 'documento' => $ids[0], 'anexos' => [$ids[1], $ids[2]]], $camila);

        $user = $container->get(HumanUserProvider::class)->loadUserByIdentifier('camila.soto@example.com');
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        ob_start();
        $container->get(EntityExportController::class)('Contrato', Request::create('/entities/Contrato/export'))->sendContent();
        $csv = (string) ob_get_clean();

        self::assertStringContainsString('firmado.txt', $csv);
        self::assertStringContainsString('plano.txt, acta.txt', $csv);
        foreach ($ids as $id) {
            self::assertStringNotContainsString($id, $csv);
        }
    }
}
