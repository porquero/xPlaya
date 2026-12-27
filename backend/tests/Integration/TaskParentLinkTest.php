<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Xplaya\Core\Http\Controller\EntityCreatePageController;
use Xplaya\Core\Http\Controller\EntityDetailPageController;
use Xplaya\Core\Http\Controller\EntityEditPageController;
use Xplaya\Core\Http\Controller\EntityListPageController;
use Xplaya\Core\Security\Human\XplayaUser;

final class TaskParentLinkTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->connection = $container->get('test.xplaya.connection');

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

        $user = new XplayaUser('user-camila', 'Camila', 'camila@example.com', null, ['role-admin'], [], true);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function detail(string $id): string
    {
        $request = Request::create('/entities/Task/' . $id, 'GET');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);

        return (string) self::getContainer()->get(EntityDetailPageController::class)('Task', $id)->getContent();
    }

    public function test_the_detail_shows_the_parent_as_one_link_instead_of_two_raw_columns(): void
    {
        $this->connection->executeStatement("INSERT INTO xplaya_account (id, name, created_at, modified_at, deleted) VALUES ('acc-link', 'Cuenta enlazada', NOW(), NOW(), 0)");
        $this->connection->executeStatement("INSERT INTO xplaya_task (id, name, status, parent_type, parent_id, created_at, modified_at, deleted) VALUES ('t-link', 'Llamar', 'not_started', 'Account', 'acc-link', NOW(), NOW(), 0)");

        $html = $this->detail('t-link');

        self::assertStringContainsString('datagrid-title">Padre', $html);
        self::assertStringContainsString('/entities/Account/acc-link', $html);
        self::assertStringContainsString('Cuenta enlazada', $html);
        self::assertStringNotContainsString('Parent type', $html);
        self::assertStringNotContainsString('acc-link</div>', $html, 'el id crudo no se muestra');
    }

    public function test_the_list_links_the_parent_column_to_the_parent_and_not_to_the_task(): void
    {
        $this->connection->executeStatement("INSERT INTO xplaya_account (id, name, created_at, modified_at, deleted) VALUES ('acc-link', 'Cuenta enlazada', NOW(), NOW(), 0)");
        $this->connection->executeStatement("INSERT INTO xplaya_task (id, name, status, parent_type, parent_id, assigned_user_id, created_at, modified_at, deleted) VALUES ('t-link', 'Llamar', 'not_started', 'Account', 'acc-link', 'user-camila', NOW(), NOW(), 0)");
        $this->connection->executeStatement("DELETE FROM xplaya_entity_list_layout WHERE entity_name = 'Task'");
        $this->connection->executeStatement("INSERT INTO xplaya_entity_list_layout (entity_name, columns, created_at, modified_at) VALUES ('Task', '[{\"field\":\"name\",\"link\":true},{\"field\":\"parentId\",\"link\":true},{\"field\":\"assignedUserId\"}]', NOW(), NOW())");

        $request = Request::create('/entities/Task', 'GET');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $html = (string) self::getContainer()->get(EntityListPageController::class)('Task', $request)->getContent();

        self::assertMatchesRegularExpression('#href="/entities/User/user-camila">\s*Camila#', $html);
        self::assertMatchesRegularExpression('#href="/entities/Account/acc-link">\s*Cuenta enlazada\s*</a>#', $html);
        self::assertDoesNotMatchRegularExpression('#href="/entities/Task/t-link[^"]*">[^<]*(<span[^>]*>)?\s*Cuenta enlazada#', $html);
    }

    public function test_the_edit_form_offers_the_type_and_a_record_picker_instead_of_two_text_boxes(): void
    {
        $this->connection->executeStatement("INSERT INTO xplaya_account (id, name, created_at, modified_at, deleted) VALUES ('acc-link', 'Cuenta enlazada', NOW(), NOW(), 0)");
        $this->connection->executeStatement("INSERT INTO xplaya_task (id, name, status, parent_type, parent_id, created_at, modified_at, deleted) VALUES ('t-link', 'Llamar', 'not_started', 'Account', 'acc-link', NOW(), NOW(), 0)");

        $request = Request::create('/entities/Task/t-link/edit', 'GET');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $html = (string) self::getContainer()->get(EntityEditPageController::class)('Task', 't-link', $request)->getContent();

        self::assertStringContainsString('data-parent-type-select', $html);
        self::assertStringContainsString('<option value="Account" selected>', $html);
        self::assertStringContainsString('value="Cuenta enlazada"', $html);
        self::assertStringContainsString('name="parentType" value="Account"', $html);
        self::assertStringNotContainsString('id="field-parentType"', $html);
        self::assertStringNotContainsString('<option value="User"', $html);
    }

    public function test_a_record_lists_its_tasks_and_creates_one_from_the_modal(): void
    {
        $this->connection->executeStatement("INSERT INTO xplaya_account (id, name, created_at, modified_at, deleted) VALUES ('acc-tasks', 'Cuenta con tareas', NOW(), NOW(), 0)");
        $this->connection->executeStatement("INSERT INTO xplaya_task (id, name, status, parent_type, parent_id, created_at, modified_at, deleted) VALUES ('t-old', 'Tarea previa', 'not_started', 'Account', 'acc-tasks', NOW(), NOW(), 0)");

        $request = Request::create('/entities/Account/acc-tasks', 'GET');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $html = (string) self::getContainer()->get(EntityDetailPageController::class)('Account', 'acc-tasks')->getContent();

        self::assertStringContainsString('xp-tasks-card', $html);
        self::assertStringContainsString('Tarea previa', $html);
        self::assertStringContainsString('create-task-modal', $html);

        $query = '?parentType=Account&parentId=acc-tasks&parentRelation=%40parent';
        $form = $this->newTask(Request::create('/entities/Task/new' . $query, 'GET'));
        self::assertStringContainsString('name="name"', $form);
        self::assertStringNotContainsString('data-parent-link', $form, 'the parent is already decided');

        $post = Request::create('/entities/Task/new' . $query, 'POST', [
            'name' => 'Desde el modal',
            'status' => 'not_started',
        ]);
        $this->newTask($post);

        self::assertSame(
            ['parent_type' => 'Account', 'parent_id' => 'acc-tasks'],
            $this->connection->fetchAssociative("SELECT parent_type, parent_id FROM xplaya_task WHERE name = 'Desde el modal'"),
        );
    }

    private function newTask(Request $request): string
    {
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        if ($request->isMethod('POST')) {
            $request->request->set('_csrf_token', self::getContainer()->get('security.csrf.token_manager')->getToken('xplaya_entity_create')->getValue());
        }

        return (string) self::getContainer()->get(EntityCreatePageController::class)('Task', $request)->getContent();
    }

    public function test_a_task_without_parent_keeps_showing_no_parent_field(): void
    {
        $this->connection->executeStatement("INSERT INTO xplaya_task (id, name, status, created_at, modified_at, deleted) VALUES ('t-free', 'Suelta', 'not_started', NOW(), NOW(), 0)");

        self::assertStringNotContainsString('link-parent-never', $this->detail('t-free'));
        self::assertStringNotContainsString('/entities/Account/', $this->detail('t-free'));
    }
}
