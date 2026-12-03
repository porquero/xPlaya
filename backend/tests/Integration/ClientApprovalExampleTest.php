<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;

/**
 * database/pruebas/aprobacion-cambio-de-cliente.sql, the example for trying
 * the approval-task flow by hand, run end to end: the script is executed as
 * written and the two rules it creates are exercised against a real database.
 */
final class ClientApprovalExampleTest extends KernelTestCase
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
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_demo.sql', 'pruebas/aprobacion-cambio-de-cliente.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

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

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    private function newContact(): string
    {
        return $this->dataAccess->create('Contact', ['firstName' => 'Ana', 'lastName' => 'Prueba'], $this->camila);
    }

    /** @return array<int, array<string, mixed>> */
    private function tasksOf(string $contactId): array
    {
        return $this->dataAccess->list('Task', new QueryCriteria(filters: ['parentId' => $contactId], limit: 50), $this->camila)->rows;
    }

    private function isClient(string $contactId): bool
    {
        return (bool) $this->dataAccess->find('Contact', $contactId, $this->camila)['cliente'];
    }

    public function test_marking_client_reverts_it_and_creates_the_approval_task(): void
    {
        $id = $this->newContact();

        $this->dataAccess->update('Contact', $id, ['cliente' => true], $this->camila);

        self::assertFalse($this->isClient($id), 'the change waits for approval');
        $tasks = $this->tasksOf($id);
        self::assertCount(1, $tasks);
        self::assertSame('aprobar_cliente', $tasks[0]['caso']);
        self::assertSame('aprobar,rechazar', $tasks[0]['acciones']);
        self::assertSame('Contact', $tasks[0]['parentType']);
        self::assertSame('user-camila', $tasks[0]['assignedUserId']);
    }

    public function test_asking_again_while_pending_does_not_duplicate_the_task(): void
    {
        $id = $this->newContact();

        $this->dataAccess->update('Contact', $id, ['cliente' => true], $this->camila);
        $this->dataAccess->update('Contact', $id, ['cliente' => true], $this->camila);

        self::assertCount(1, $this->tasksOf($id));
    }

    public function test_approving_makes_the_contact_a_client_without_a_new_request(): void
    {
        $id = $this->newContact();
        $this->dataAccess->update('Contact', $id, ['cliente' => true], $this->camila);
        $taskId = (string) $this->tasksOf($id)[0]['id'];

        $this->dataAccess->update('Task', $taskId, ['respuesta' => 'aprobar'], $this->camila);

        self::assertTrue($this->isClient($id));
        self::assertCount(1, $this->tasksOf($id), 'approving must not open another request');
    }

    public function test_rejecting_leaves_the_contact_as_it_was(): void
    {
        $id = $this->newContact();
        $this->dataAccess->update('Contact', $id, ['cliente' => true], $this->camila);
        $taskId = (string) $this->tasksOf($id)[0]['id'];

        $this->dataAccess->update('Task', $taskId, ['respuesta' => 'rechazar'], $this->camila);

        self::assertFalse($this->isClient($id));
    }

    public function test_after_a_rejection_a_new_request_opens_a_new_task(): void
    {
        $id = $this->newContact();
        $this->dataAccess->update('Contact', $id, ['cliente' => true], $this->camila);
        $this->dataAccess->update('Task', (string) $this->tasksOf($id)[0]['id'], ['respuesta' => 'rechazar'], $this->camila);

        $this->dataAccess->update('Contact', $id, ['cliente' => true], $this->camila);

        self::assertCount(2, $this->tasksOf($id));
    }
}
