<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/** A code-building formula using the text functions, saved on an entity: it fills the code on create and keeps a value already written. */
final class TextFormulaSkuTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);
            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
        $container->get(EntityMetaProviderInterface::class)->invalidate();

        // Account already has name, description and industry, all text.
        $synchronizer->setEntityFormula(
            'Account',
            "description: coalesce(description, upper(alnum(left(word(name,1),3)) ~ '-' ~ alnum(left(industry,3))))",
        );
        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    private function code(string $id): string
    {
        return (string) $this->connection->fetchOne('SELECT description FROM xplaya_account WHERE id = ?', [$id]);
    }

    public function test_the_formula_fills_the_code_on_create_and_keeps_it_on_edit(): void
    {
        $id = $this->dataAccess->create('Account', ['name' => 'Filtro de aceite', 'industry' => 'Mobil'], $this->camila);
        self::assertSame('FIL-MOB', $this->code($id));

        $this->dataAccess->update('Account', $id, ['name' => 'Bujía especial'], $this->camila);
        self::assertSame('FIL-MOB', $this->code($id), 'a value already written is not overwritten');
    }

    public function test_an_empty_optional_field_does_not_break_the_formula(): void
    {
        $id = $this->dataAccess->create('Account', ['name' => 'Engrase'], $this->camila);

        self::assertSame('ENG-', $this->code($id));
    }
}
