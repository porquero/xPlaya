<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Xplaya\Core\Access\Contract\AutomationRunGatewayInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Admin\AutomationAdministrator;
use Xplaya\Core\Admin\SchemaSynchronizer;
use Xplaya\Core\Http\Controller\AutomationDeleteController;
use Xplaya\Core\Http\Controller\AutomationFormPageController;
use Xplaya\Core\Http\Controller\AutomationListPageController;
use Xplaya\Core\Http\Controller\AutomationRetryController;
use Xplaya\Core\Http\Controller\AutomationRunsPageController;
use Xplaya\Core\Http\Controller\AutomationToggleController;

/**
 * The administration screens of the automation rules, driven through their
 * controllers with real requests (the project has no browser test client):
 * what is rendered, what is saved, what is refused and shown back.
 *
 * It checks the pages render without errors and that each action does what
 * it says; how they look is for the browser.
 */
final class AutomationScreensTest extends KernelTestCase
{
    private Connection $connection;
    private AutomationAdministrator $admin;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->admin = $container->get('test.xplaya.automation_administrator');

        $this->reloadFixtures();
        // The system ships a base rule; these tests count only their own.
        $this->connection->executeStatement('DELETE FROM xplaya_automation_rule');

        /** @var SchemaSynchronizer $synchronizer */
        $synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $synchronizer->createEntity('Venta', 'venta');
        $synchronizer->addField('Venta', 'estado', 'estado', FieldType::String, nullable: true);
        $synchronizer->addField('Venta', 'nota', 'nota', FieldType::String, nullable: true);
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

    /**
     * @param array<string, mixed> $post
     */
    private function request(string $method = 'GET', array $post = [], string $csrfId = ''): Request
    {
        $container = self::getContainer();

        $request = Request::create('/admin/automations', $method, $post);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);

        // The token is minted inside the session of this very request.
        if ($csrfId !== '') {
            $request->request->set('_csrf_token', $container->get(CsrfTokenManagerInterface::class)->getToken($csrfId)->getValue());
        }

        return $request;
    }

    /** @return array<int, string> */
    private static function flashes(Request $request, string $type): array
    {
        return $request->getSession()->getFlashBag()->get($type);
    }

    /** @return array<string, mixed> */
    private function validForm(string $name = 'Marca la nota'): array
    {
        return [
            'name' => $name,
            'entityName' => 'Venta',
            'event' => 'afterUpdate',
            'executionMode' => 'atomic',
            'conditions' => '[{"field": "estado", "operator": "changed"}]',
            'actions' => '[{"type": "updateRecord", "set": [{"field": "nota", "value": "tocada"}]}]',
        ];
    }

    public function test_the_list_renders_with_and_without_rules(): void
    {
        $list = self::getContainer()->get(AutomationListPageController::class);

        $this->request();
        self::assertStringContainsString('Todavía no hay reglas automáticas', (string) $list()->getContent());

        $this->admin->create('Mi regla', 'Venta', 'afterUpdate', 'atomic', [], [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'x']]]]);
        $this->request();
        $html = (string) $list()->getContent();
        self::assertStringContainsString('Mi regla', $html);
        self::assertStringContainsString('Atómica', $html);
        self::assertStringContainsString('Activa', $html);
    }

    public function test_the_form_renders_new_and_edit_with_the_stored_json(): void
    {
        $form = self::getContainer()->get(AutomationFormPageController::class);
        $id = $this->admin->create('Mi regla', 'Venta', 'afterUpdate', 'eventual', [], [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'x']]]]);

        $new = $form($this->request(), null);
        self::assertSame(200, $new->getStatusCode());
        self::assertStringContainsString('Nueva regla automática', (string) $new->getContent());

        $edit = $form($this->request(), $id);
        self::assertStringContainsString('Editar regla automática', (string) $edit->getContent());
        self::assertStringContainsString('&quot;type&quot;: &quot;updateRecord&quot;', (string) $edit->getContent());

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $form($this->request(), 'no-existe');
    }

    public function test_saving_a_valid_rule_creates_it_and_goes_back_to_the_list(): void
    {
        $form = self::getContainer()->get(AutomationFormPageController::class);

        $request = $this->request('POST', $this->validForm(), 'xplaya_admin_automation_form');
        $response = $form($request, null);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(['Regla creada.'], self::flashes($request, 'success'));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_automation_rule WHERE name = 'Marca la nota' AND origin = 'manual'"));
    }

    public function test_a_refused_rule_is_shown_again_with_every_problem_and_saves_nothing(): void
    {
        $form = self::getContainer()->get(AutomationFormPageController::class);

        $post = $this->validForm('Rota');
        $post['conditions'] = '[{"field": "inventado", "operator": "changed"}]';
        $post['actions'] = '[{"type": "adjustField", "field": "nota", "by": "1"}]';
        $response = $form($this->request('POST', $post, 'xplaya_admin_automation_form'), null);

        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getContent();
        self::assertStringContainsString('La regla no se guardó', $html);
        self::assertStringContainsString('conditions[0].field', $html);
        self::assertStringContainsString('actions[0].field', $html);
        self::assertStringContainsString('Rota', $html, 'what was typed comes back');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM xplaya_automation_rule'));
    }

    public function test_json_that_does_not_parse_is_reported_not_thrown(): void
    {
        $form = self::getContainer()->get(AutomationFormPageController::class);

        $post = $this->validForm();
        $post['actions'] = '[{"type": ';
        $response = $form($this->request('POST', $post, 'xplaya_admin_automation_form'), null);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('no es un JSON válido', (string) $response->getContent());
    }

    public function test_editing_keeps_the_entity_and_saves_the_changes(): void
    {
        $form = self::getContainer()->get(AutomationFormPageController::class);
        $id = $this->admin->create('Vieja', 'Venta', 'afterUpdate', 'atomic', [], [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'x']]]]);

        $post = $this->validForm('Nueva');
        $post['entityName'] = 'Account'; // ignored: the entity of a rule never changes
        $post['executionMode'] = 'eventual';
        $response = $form($this->request('POST', $post, 'xplaya_admin_automation_form'), $id);

        self::assertInstanceOf(RedirectResponse::class, $response);
        $rule = $this->admin->find($id);
        self::assertSame(['Nueva', 'Venta', 'eventual'], [$rule['name'], $rule['entityName'], $rule['executionMode']]);
    }

    public function test_a_form_without_a_valid_csrf_token_is_refused(): void
    {
        $form = self::getContainer()->get(AutomationFormPageController::class);

        $this->expectException(\Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException::class);
        $form($this->request('POST', $this->validForm()), null);
    }

    public function test_toggle_switches_a_rule_off_and_on_and_refuses_to_switch_on_a_broken_one(): void
    {
        $toggle = self::getContainer()->get(AutomationToggleController::class);
        $id = $this->admin->create('Mi regla', 'Venta', 'afterUpdate', 'atomic', [], [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'x']]]]);

        $toggle($id, $this->request('POST', [], 'xplaya_admin_automation_toggle'));
        self::assertFalse($this->admin->find($id)['isActive']);

        // The schema moved on while it was off.
        $this->connection->executeStatement("UPDATE xplaya_automation_rule SET conditions = '[{\"field\": \"campoBorrado\", \"operator\": \"changed\"}]' WHERE id = ?", [$id]);

        $request = $this->request('POST', [], 'xplaya_admin_automation_toggle');
        $toggle($id, $request);
        self::assertFalse($this->admin->find($id)['isActive'], 'it stays off');
        self::assertStringContainsString('campoBorrado', self::flashes($request, 'error')[0]);
    }

    public function test_delete_removes_the_rule(): void
    {
        $delete = self::getContainer()->get(AutomationDeleteController::class);
        $id = $this->admin->create('Mi regla', 'Venta', 'afterUpdate', 'atomic', [], [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'x']]]]);

        $delete($id, $this->request('POST', [], 'xplaya_admin_automation_delete'));

        self::assertSame([], $this->admin->all());
    }

    public function test_the_runs_screen_lists_runs_filters_by_status_and_offers_retry_only_on_a_failed_eventual_one(): void
    {
        $runsGateway = self::getContainer()->get(AutomationRunGatewayInterface::class);
        $runsGateway->claim('run-a', 'rule-1', 'Falla', 'Venta', 'v1', 'afterUpdate', 'eventual', 'k1', '{"kind":"updated","before":{},"after":{}}');
        $runsGateway->markFailed('run-a', 2, 'boom');
        $runsGateway->claim('run-b', 'rule-1', 'Anda', 'Venta', 'v2', 'afterUpdate', 'eventual', 'k2', null);
        $runsGateway->markDone('run-b');

        $screen = self::getContainer()->get(AutomationRunsPageController::class);

        $all = (string) $screen($this->request())->getContent();
        self::assertStringContainsString('Falla', $all);
        self::assertStringContainsString('Anda', $all);
        self::assertStringContainsString('Paso 2: boom', $all);
        self::assertSame(1, substr_count($all, 'Reintentar desde el paso 2'));

        $request = Request::create('/admin/automations/runs', 'GET', ['status' => 'failed']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $failedOnly = (string) $screen($request)->getContent();
        self::assertStringContainsString('Falla', $failedOnly);
        self::assertStringNotContainsString('Anda', $failedOnly);
    }

    public function test_retry_reports_what_happened(): void
    {
        $retry = self::getContainer()->get(AutomationRetryController::class);

        // Nothing to retry: a refusal is a message, not an error page.
        $request = $this->request('POST', [], 'xplaya_admin_automation_retry');
        $retry('no-existe', $request);
        self::assertStringContainsString('no existe', self::flashes($request, 'error')[0]);

        // A real failed run, whose rule fixes itself: the retry completes it.
        $id = $this->admin->create('Se arregla', 'Venta', 'afterUpdate', 'eventual', [], [['type' => 'createRecord', 'entity' => 'Venta', 'set' => [['field' => 'nota', 'value' => 'hija']]]]);
        $runs = self::getContainer()->get(AutomationRunGatewayInterface::class);
        $change = new \Xplaya\Core\Access\Automation\RecordChange('Venta', 'v1', \Xplaya\Core\Access\Automation\ChangeKind::Updated, ['id' => 'v1'], ['id' => 'v1'], 'k1');
        $runs->claim('run-r', $id, 'Se arregla', 'Venta', 'v1', 'afterUpdate', 'eventual', 'k1', $change->toSnapshot());
        $runs->markFailed('run-r', 1, 'antes fallaba');

        $request = $this->request('POST', [], 'xplaya_admin_automation_retry');
        $retry('run-r', $request);

        self::assertSame(['La ejecución se completó.'], self::flashes($request, 'success'));
        self::assertSame('done', $runs->find('run-r')['status']);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_venta WHERE nota = 'hija'"));
    }
}
