<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\InvalidActionResponseException;
use Xplaya\Core\Access\Exception\InvalidEnumValueException;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;

/**
 * The seeded task fields - caso, acciones (a palette of buttons) and
 * respuesta - against a real database: what a task may be answered with, and
 * that an answer is final.
 *
 * Fixture reload copied from AutomationAtomicHookTest::reloadFixtures().
 */
final class TaskActionsTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private EntityMetaProviderInterface $entities;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->entities = $container->get(EntityMetaProviderInterface::class);

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);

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
        $this->entities->invalidate();

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    private function newTask(string $acciones = 'aprobar,rechazar'): string
    {
        return $this->dataAccess->create('Task', ['name' => 'Revisar', 'caso' => 'aprobar_descuento', 'acciones' => $acciones, 'status' => 'not_started'], $this->camila);
    }

    public function test_task_carries_the_seeded_action_fields(): void
    {
        $meta = $this->entities->get('Task');

        self::assertNotNull($meta->fieldByLogicalName('caso'));
        self::assertSame('respuesta', $meta->fieldByLogicalName('acciones')?->actionsTarget);
        self::assertCount(4, $meta->fieldByLogicalName('acciones')->enumOptions);
    }

    public function test_the_offered_actions_are_stored_clean(): void
    {
        $id = $this->newTask(' aprobar , rechazar,aprobar');

        self::assertSame('aprobar,rechazar', $this->dataAccess->find('Task', $id, $this->camila)['acciones']);
    }

    public function test_an_action_outside_the_catalog_cannot_be_offered(): void
    {
        $this->expectException(InvalidEnumValueException::class);

        $this->newTask('aprobar,inventada');
    }

    public function test_the_response_must_be_one_of_the_offered_actions(): void
    {
        $id = $this->newTask('aprobar,rechazar');

        $this->expectException(InvalidActionResponseException::class);

        $this->dataAccess->update('Task', $id, ['respuesta' => 'enterado'], $this->camila);
    }

    public function test_a_valid_response_is_saved(): void
    {
        $id = $this->newTask();

        $this->dataAccess->update('Task', $id, ['respuesta' => 'aprobar'], $this->camila);

        self::assertSame('aprobar', $this->dataAccess->find('Task', $id, $this->camila)['respuesta']);
    }

    public function test_an_answered_task_cannot_be_answered_again_with_another_action(): void
    {
        $id = $this->newTask();
        $this->dataAccess->update('Task', $id, ['respuesta' => 'aprobar'], $this->camila);

        try {
            $this->dataAccess->update('Task', $id, ['respuesta' => 'rechazar'], $this->camila);
            self::fail('a second, different answer must be refused');
        } catch (InvalidActionResponseException $e) {
            self::assertSame(InvalidActionResponseException::ALREADY_ANSWERED, $e->reason);
        }

        $this->dataAccess->update('Task', $id, ['respuesta' => 'aprobar'], $this->camila);
        self::assertSame('aprobar', $this->dataAccess->find('Task', $id, $this->camila)['respuesta']);
    }

    public function test_a_task_with_no_offered_actions_accepts_no_response(): void
    {
        $id = $this->dataAccess->create('Task', ['name' => 'Manual', 'status' => 'not_started'], $this->camila);

        $this->expectException(InvalidActionResponseException::class);

        $this->dataAccess->update('Task', $id, ['respuesta' => 'aprobar'], $this->camila);
    }

    public function test_the_response_field_of_a_palette_is_validated_when_it_is_set(): void
    {
        $synchronizer = self::getContainer()->get('test.xplaya.schema_synchronizer');

        foreach ([['acciones', 'noExiste'], ['acciones', 'acciones'], ['acciones', 'status']] as [$field, $target]) {
            try {
                $synchronizer->setFieldActionsTarget('Task', $field, $target);
                self::fail("{$target} must be refused as the response field");
            } catch (\LogicException) {
                self::addToAssertionCount(1);
            }
        }

        $synchronizer->setFieldActionsTarget('Task', 'acciones', null);
        self::assertNull($this->entities->get('Task')->fieldByLogicalName('acciones')->actionsTarget);

        $synchronizer->setFieldActionsTarget('Task', 'acciones', 'respuesta');
        self::assertSame('respuesta', $this->entities->get('Task')->fieldByLogicalName('acciones')->actionsTarget);
    }
}
