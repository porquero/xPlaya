<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\DuplicateAutonumberException;
use Xplaya\Core\Access\Exception\FieldNotAllowedException;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/** The folio that the system puts on each new record. */
final class AutonumberFieldTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private SchemaSynchronizer $synchronizer;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);
            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            foreach ((new \Xplaya\Core\Access\Migration\SqlStatementSplitter())->split($sql) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
        $container->get(EntityMetaProviderInterface::class)->invalidate();

        $this->synchronizer->createEntity('Orden', 'orden');
        $this->synchronizer->addField('Orden', 'folio', 'folio', FieldType::String, nullable: true, format: FieldFormat::Autonumber);
        $this->synchronizer->setAutonumber('Orden', 'folio', 'OC-', 4, 97);
        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    private function folio(string $id): string
    {
        return (string) $this->dataAccess->find('Orden', $id, $this->camila)['folio'];
    }

    public function test_each_new_record_gets_the_next_folio(): void
    {
        $a = $this->dataAccess->create('Orden', ['name' => 'A'], $this->camila);
        $b = $this->dataAccess->create('Orden', ['name' => 'B'], $this->camila);

        self::assertSame('OC-0097', $this->folio($a));
        self::assertSame('OC-0098', $this->folio($b));
    }

    public function test_the_folio_cannot_be_changed_afterwards(): void
    {
        $id = $this->dataAccess->create('Orden', ['name' => 'A'], $this->camila);
        try {
            $this->dataAccess->update('Orden', $id, ['name' => 'A2', 'folio' => 'OC-9999'], $this->camila);
            self::fail('El folio no se puede cambiar');
        } catch (FieldNotAllowedException) {
        }

        self::assertSame('OC-0097', $this->folio($id));
    }

    public function test_a_folio_brought_with_the_record_is_kept_and_a_repeated_one_is_refused(): void
    {
        $id = $this->dataAccess->create('Orden', ['name' => 'Vieja', 'folio' => '002166'], $this->camila);
        self::assertSame('002166', $this->folio($id));

        $this->expectException(DuplicateAutonumberException::class);
        $this->dataAccess->create('Orden', ['name' => 'Otra', 'folio' => '002166'], $this->camila);
    }

    public function test_the_counter_skips_a_folio_that_is_already_taken(): void
    {
        $this->dataAccess->create('Orden', ['name' => 'Traída', 'folio' => 'OC-0097'], $this->camila);
        $id = $this->dataAccess->create('Orden', ['name' => 'Nueva'], $this->camila);

        self::assertSame('OC-0098', $this->folio($id));
    }
}
