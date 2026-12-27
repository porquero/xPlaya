<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Exception\InvalidFieldFormatException;
use Xplaya\Core\Access\Exception\InvalidFieldValueException;
use Xplaya\Core\Access\Exception\RequiredFieldMissingException;
use Xplaya\Core\Access\Migration\SqlStatementSplitter;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;

/** A save never stores a link to a record that does not exist. */
final class ReferenceValidationTest extends KernelTestCase
{
    private DataAccessInterface $dataAccess;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = (string) file_get_contents(dirname(__DIR__, 3) . '/database/' . $file);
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

    public function test_a_relation_to_a_missing_record_is_refused_on_create_and_update(): void
    {
        $this->assertRefused(fn () => $this->dataAccess->create('Contact', ['firstName' => 'Ana', 'lastName' => 'Paz', 'accountId' => 'no-existe'], $this->camila));

        $id = $this->dataAccess->create('Contact', ['firstName' => 'Ana', 'lastName' => 'Paz', 'accountId' => 'acct-andes-sur'], $this->camila);
        $this->assertRefused(fn () => $this->dataAccess->update('Contact', $id, ['accountId' => 'no-existe'], $this->camila));
        self::assertSame('acct-andes-sur', $this->dataAccess->find('Contact', $id, $this->camila)['accountId']);
    }

    public function test_a_missing_user_team_or_parent_is_refused(): void
    {
        $this->assertRefused(fn () => $this->dataAccess->create('Task', ['name' => 'T', 'status' => 'not_started', 'assignedUserId' => 'no-existe'], $this->camila));
        $this->assertRefused(fn () => $this->dataAccess->create('Task', ['name' => 'T', 'status' => 'not_started', 'teams' => ['no-existe']], $this->camila));
        $this->assertRefused(fn () => $this->dataAccess->create('Task', ['name' => 'T', 'status' => 'not_started', 'parentType' => 'Account', 'parentId' => 'no-existe'], $this->camila));
    }

    public function test_a_task_needs_a_name(): void
    {
        $this->expectException(RequiredFieldMissingException::class);
        $this->dataAccess->create('Task', ['name' => '', 'status' => 'not_started'], $this->camila);
    }

    public function test_a_user_needs_a_valid_email(): void
    {
        $this->expectException(InvalidFieldFormatException::class);
        $this->dataAccess->create('User', ['name' => 'Ana', 'email' => 'xx', 'userType' => 'regular'], $this->camila);
    }

    public function test_an_exchange_rate_keeps_small_values(): void
    {
        $id = $this->dataAccess->create('Moneda', ['name' => 'Prueba', 'codigo' => 'PRB', 'tasaConversion' => '0,0012'], $this->camila);
        self::assertSame('0.00120000', $this->dataAccess->find('Moneda', $id, $this->camila)['tasaConversion']);
    }

    private function assertRefused(\Closure $save): void
    {
        try {
            $save();
            self::fail('The save was accepted.');
        } catch (InvalidFieldValueException) {
            $this->addToAssertionCount(1);
        }
    }
}
