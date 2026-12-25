<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Xplaya\Core\Access\Contract\HelpGatewayInterface;
use Xplaya\Core\Access\Help\InvalidHelpException;
use Xplaya\Core\Admin\Help\HelpImportReport;
use Xplaya\Core\Http\Controller\DashboardController;
use Xplaya\Core\Http\Controller\HelpListPageController;
use Xplaya\Core\Security\Human\XplayaUser;

/**
 * The help module against a real base: the import, the editing screen's
 * administrator, and the panel as a person sees it (the button, who gets
 * which entry, and nothing at all where there is no help).
 */
final class HelpModuleTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get('test.xplaya.connection');

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = (string) file_get_contents($database . '/' . $file);
            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            foreach ((new \Xplaya\Core\Access\Migration\SqlStatementSplitter())->split($sql) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
    }

    private function seedFile(): string
    {
        // Git puede dejar el archivo con fin de línea de Windows, y las
        // pruebas reemplazan trozos que abarcan dos líneas.
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/database/ejemplos/ayuda-semilla.yaml'));
    }

    /** @param list<string> $roles */
    private function actAs(array $roles, bool $isAdmin = false): void
    {
        $user = new XplayaUser('user-x', 'X', 'x@example.com', null, $roles, [], $isAdmin);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function request(string $route, array $attributes = []): Request
    {
        $request = Request::create('/');
        $request->attributes->add(['_route' => $route] + $attributes);
        self::getContainer()->get('request_stack')->push($request);

        return $request;
    }

    public function test_the_example_seed_file_imports_and_is_idempotent(): void
    {
        $importer = self::getContainer()->get('test.xplaya.help_importer');

        $first = $importer->import($this->seedFile());
        self::assertSame(3, $first->count(HelpImportReport::CREATED));

        $second = $importer->import($this->seedFile());
        self::assertSame(3, $second->count(HelpImportReport::UNCHANGED));
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM xplaya_help'));
    }

    public function test_the_context_index_holds_the_union_of_the_entrys_and_its_steps(): void
    {
        self::getContainer()->get('test.xplaya.help_importer')->import($this->seedFile());

        $contexts = $this->connection->fetchFirstColumn(
            "SELECT c.context FROM xplaya_help_context c JOIN xplaya_help h ON h.id = c.help_id WHERE h.help_key = 'getting-started'",
        );

        self::assertSame(['Dashboard.home'], $contexts);
        $found = self::getContainer()->get(HelpGatewayInterface::class)->findActiveByContexts(['Account.list']);
        self::assertSame(['create-account'], array_map(static fn ($e): string => $e->key, $found));
    }

    public function test_a_file_with_one_bad_entry_writes_nothing_to_the_base(): void
    {
        $yaml = $this->seedFile() . "\n- key: roto\n  version: 1\n  title: Roto\n  steps:\n    - text: x\n      context: Fantasma.list\n";

        try {
            self::getContainer()->get('test.xplaya.help_importer')->import($yaml);
            self::fail('the file should have been refused');
        } catch (InvalidHelpException $e) {
            self::assertStringContainsString('Fantasma', $e->getMessage());
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM xplaya_help'));
    }

    public function test_editing_by_hand_counts_an_edit_and_keeps_a_later_seed_update_away(): void
    {
        $container = self::getContainer();
        $importer = $container->get('test.xplaya.help_importer');
        $admin = $container->get('test.xplaya.help_administrator');
        $importer->import($this->seedFile());

        $entry = $container->get(HelpGatewayInterface::class)->findByKey('create-account');
        \assert($entry !== null);
        $yaml = str_replace('Crear una cuenta', 'Crear una cuenta nueva', $admin->export($entry->id));
        $admin->update($entry->id, $yaml);

        $edited = $container->get(HelpGatewayInterface::class)->findByKey('create-account');
        self::assertSame(1, $edited?->localVersion);
        self::assertSame('seed', $edited?->origin);

        $report = $importer->import(str_replace("key: create-account\n  version: 1", "key: create-account\n  version: 2", $this->seedFile()));
        self::assertStringContainsString('actualización disponible', implode(' ', array_column($report->items(), 'message')));
        self::assertSame('Crear una cuenta nueva', $container->get(HelpGatewayInterface::class)->findByKey('create-account')?->title);
    }

    public function test_the_key_of_an_entry_cannot_be_changed_by_hand(): void
    {
        $container = self::getContainer();
        $container->get('test.xplaya.help_importer')->import($this->seedFile());
        $admin = $container->get('test.xplaya.help_administrator');
        $entry = $container->get(HelpGatewayInterface::class)->findByKey('create-account');
        \assert($entry !== null);

        $this->expectException(InvalidHelpException::class);
        $admin->update($entry->id, str_replace('key: create-account', 'key: otra-clave', $admin->export($entry->id)));
    }

    public function test_a_deleted_key_can_be_created_again(): void
    {
        $container = self::getContainer();
        $admin = $container->get('test.xplaya.help_administrator');
        $id = $admin->create($admin->template());
        $admin->delete($id);

        self::assertSame($id, $admin->create($admin->template()));
    }

    public function test_the_button_and_the_panel_show_only_for_the_roles_the_entry_lists(): void
    {
        $container = self::getContainer();
        $container->get('test.xplaya.help_importer')->import($this->seedFile());

        // role-sales-rep sees only what has no roles or lists it; on the dashboard that is "getting-started".
        $this->actAs(['role-sales-rep']);
        $this->request('xplaya_dashboard', ['_help_context' => 'Dashboard.home']);
        $html = (string) $container->get(DashboardController::class)()->getContent();

        self::assertStringContainsString('id="xplaya-help-toggle"', $html);
        self::assertStringContainsString('role="complementary"', $html);
        self::assertStringContainsString('"getting-started"', $html);
        self::assertStringContainsString('"matching":["getting-started"]', $html);
    }

    public function test_a_screen_without_help_has_no_button(): void
    {
        $container = self::getContainer();
        $container->get('test.xplaya.help_importer')->import($this->seedFile());

        $this->actAs(['role-admin'], true);
        $this->request('xplaya_entity_list', ['type' => 'Task']);

        self::assertNull($container->get('test.xplaya.help_panel')->forRequest(self::getContainer()->get('request_stack')->getCurrentRequest()));
    }

    public function test_the_exact_screen_wins_and_creating_counts_as_editing(): void
    {
        $container = self::getContainer();
        $container->get('test.xplaya.help_importer')->import($this->seedFile());
        $panel = $container->get('test.xplaya.help_panel');

        $this->actAs(['role-sales-rep']);
        $request = $this->request('xplaya_entity_new', ['type' => 'Account']);
        $data = $panel->forRequest($request);

        self::assertSame('Account.edit', $data['context']);
        self::assertSame(['create-account'], $data['matching']);
        self::assertSame(1, $data['entries']['create-account']['current']);
        self::assertSame('add-contact', $data['entries']['create-account']['next']['key']);
    }

    public function test_next_is_hidden_when_the_person_cannot_see_that_entry(): void
    {
        $container = self::getContainer();
        $container->get('test.xplaya.help_importer')->import("- key: first\n  version: 1\n  title: Primera\n  next: second\n  contexts: [Dashboard.home]\n  steps:\n    - text: x\n- key: second\n  version: 1\n  title: Segunda\n  roles: [role-admin]\n  steps:\n    - text: y\n");

        $this->actAs(['role-sales-rep']);
        $request = $this->request('xplaya_dashboard', ['_help_context' => 'Dashboard.home']);
        $data = $container->get('test.xplaya.help_panel')->forRequest($request);

        self::assertNull($data['entries']['first']['next']);
        self::assertSame(['first'], $data['all']);
    }

    public function test_an_inactive_entry_is_not_offered_and_an_administrator_sees_the_rest(): void
    {
        $container = self::getContainer();
        $container->get('test.xplaya.help_importer')->import($this->seedFile());
        $admin = $container->get('test.xplaya.help_administrator');
        $entry = $container->get(HelpGatewayInterface::class)->findByKey('getting-started');
        \assert($entry !== null);
        $admin->setActive($entry->id, false);

        $this->actAs(['role-admin'], true);
        $request = $this->request('xplaya_dashboard', ['_help_context' => 'Dashboard.home']);
        $panel = $container->get('test.xplaya.help_panel');

        self::assertNull($panel->forRequest($request));

        $request = $this->request('xplaya_entity_list', ['type' => 'Contact']);
        $data = $panel->forRequest($request);
        self::assertSame(['add-contact'], $data['matching']);
        self::assertSame(['create-account', 'add-contact'], $data['all']);
    }

    public function test_the_administration_screen_is_refused_without_the_permission(): void
    {
        $list = self::getContainer()->get(HelpListPageController::class);

        $this->actAs(['role-sales-rep']);
        $this->request('xplaya_admin_help');

        $this->expectException(AccessDeniedException::class);
        $list();
    }

    public function test_the_permission_opens_the_administration_screen(): void
    {
        $this->connection->executeStatement("INSERT INTO xplaya_role_permission_global (role_id, permission, value) VALUES ('role-sales-rep', 'helpManage', 'yes')");
        $this->actAs(['role-sales-rep']);
        $this->request('xplaya_admin_help');

        self::assertStringContainsString('Todavía no hay ayudas', (string) self::getContainer()->get(HelpListPageController::class)()->getContent());
    }

    public function test_an_administrator_opens_the_administration_screen_without_the_permission(): void
    {
        $this->actAs(['role-finance'], true);
        $this->request('xplaya_admin_help');

        self::assertStringContainsString('Todavía no hay ayudas', (string) self::getContainer()->get(HelpListPageController::class)()->getContent());
    }

    public function test_step_text_is_escaped_in_what_the_panel_receives(): void
    {
        $container = self::getContainer();
        $container->get('test.xplaya.help_importer')->import("- key: tricky\n  version: 1\n  title: Truco\n  contexts: [Dashboard.home]\n  steps:\n    - text: \"<script>alert(1)</script> **ok**\"\n");

        $this->actAs(['role-admin'], true);
        $request = $this->request('xplaya_dashboard', ['_help_context' => 'Dashboard.home']);
        $html = $container->get('test.xplaya.help_panel')->forRequest($request)['entries']['tricky']['steps'][0]['html'];

        self::assertSame('&lt;script&gt;alert(1)&lt;/script&gt; <strong>ok</strong>', $html);
    }
}
