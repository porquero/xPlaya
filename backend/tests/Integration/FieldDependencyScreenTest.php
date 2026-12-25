<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Admin\SchemaSynchronizer;
use Xplaya\Core\Http\Controller\EntityCreatePageController;
use Xplaya\Core\Http\Controller\EntityDetailPageController;
use Xplaya\Core\Http\Controller\EntityEditPageController;
use Xplaya\Core\Http\Controller\SchemaEntityDependenciesPageController;
use Xplaya\Core\Http\Controller\SchemaEntityDetailPageController;
use Xplaya\Core\Security\Human\XplayaUser;

/**
 * La pantalla "Dependencias" de una entidad, manejada por su controlador con
 * peticiones reales (el proyecto no tiene cliente de navegador en pruebas):
 * qué se pinta, qué se guarda y qué se rechaza y se muestra de vuelta.
 */
final class FieldDependencyScreenTest extends KernelTestCase
{
    private Connection $connection;
    private EntityMetaProviderInterface $entities;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->entities = $container->get(EntityMetaProviderInterface::class);
        $this->reloadFixtures();

        /** @var SchemaSynchronizer $synchronizer */
        $synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $synchronizer->createEntity('Claim', 'claim');
        $synchronizer->addField('Claim', 'status', 'status', FieldType::Enum, nullable: true);
        $synchronizer->addEnumValue('Claim', 'status', 'open', 'Abierto');
        $synchronizer->addEnumValue('Claim', 'status', 'rejected', 'Rechazado');
        $synchronizer->addField('Claim', 'reason', 'reason', FieldType::String, nullable: true);

        $user = new XplayaUser('user-camila', 'Camila', 'camila@example.com', null, ['role-admin'], [], true);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function reloadFixtures(): void
    {
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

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

    /** @param array<string, mixed> $post */
    private function request(string $method = 'GET', array $post = []): Request
    {
        $container = self::getContainer();

        $request = Request::create('/admin/schema/entities/Claim/dependencies', $method, $post);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);

        if ($method === 'POST') {
            $request->request->set('_csrf_token', $container->get(CsrfTokenManagerInterface::class)->getToken('xplaya_admin_schema_entity_dependencies')->getValue());
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private function validPost(): array
    {
        return ['rules' => [[
            'effect' => 'required',
            'targetField' => 'reason',
            'controllerField' => 'status',
            'operator' => 'equals',
            'values' => ['rejected'],
        ]]];
    }

    public function test_the_screen_renders_empty_and_offers_the_catalog_of_a_list_field(): void
    {
        $controller = self::getContainer()->get(SchemaEntityDependenciesPageController::class);

        $response = $controller('Claim', $this->request());
        $html = (string) $response->getContent();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('todavía no tiene dependencias', $html);
        self::assertStringContainsString('Rechazado', $html, 'los valores del catálogo viajan a la pantalla');
    }

    public function test_saving_stores_the_rule_and_redirects(): void
    {
        $controller = self::getContainer()->get(SchemaEntityDependenciesPageController::class);

        $response = $controller('Claim', $this->request('POST', $this->validPost()));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertCount(1, $this->entities->get('Claim')->fieldDependencies);

        $html = (string) $controller('Claim', $this->request())->getContent();
        self::assertStringContainsString('data-operator="equals"', $html, 'la regla guardada se vuelve a pintar');
    }

    public function test_an_invalid_rule_is_shown_back_and_nothing_is_saved(): void
    {
        $controller = self::getContainer()->get(SchemaEntityDependenciesPageController::class);
        $post = $this->validPost();
        $post['rules'][0]['values'] = ['inventado'];

        $response = $controller('Claim', $this->request('POST', $post));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no está entre los valores', (string) $response->getContent());
        self::assertSame([], $this->entities->get('Claim')->fieldDependencies);
    }

    public function test_blank_rows_are_ignored_and_saving_nothing_clears_the_rules(): void
    {
        $controller = self::getContainer()->get(SchemaEntityDependenciesPageController::class);
        $controller('Claim', $this->request('POST', $this->validPost()));

        $controller('Claim', $this->request('POST', ['rules' => [['effect' => 'visible', 'targetField' => '', 'controllerField' => '', 'operator' => '']]]));

        self::assertSame([], $this->entities->get('Claim')->fieldDependencies);
    }

    public function test_the_entity_page_has_the_dependencies_button(): void
    {
        $detail = self::getContainer()->get(SchemaEntityDetailPageController::class);
        $this->request();

        $html = (string) $detail('Claim')->getContent();

        self::assertStringContainsString('/admin/schema/entities/Claim/dependencies', $html);
        self::assertStringContainsString('Dependencias', $html);
    }

    /** @return array<int, array<string, mixed>> */
    private function visibleRule(): array
    {
        return [['targetField' => 'reason', 'effect' => 'visible', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['rejected']]];
    }

    public function test_the_create_form_carries_the_rules_and_marks_each_cell(): void
    {
        self::getContainer()->get('test.xplaya.schema_synchronizer')->setFieldDependencies('Claim', $this->visibleRule());

        $html = (string) self::getContainer()->get(EntityCreatePageController::class)('Claim', $this->request())->getContent();

        self::assertStringContainsString('id="field-dependency-rules"', $html);
        self::assertStringContainsString('data-field-cell="reason"', $html);
        self::assertStringContainsString('data-layout-row', $html);
    }

    public function test_a_form_without_rules_carries_no_rules_block(): void
    {
        $html = (string) self::getContainer()->get(EntityCreatePageController::class)('Claim', $this->request())->getContent();

        self::assertStringNotContainsString('id="field-dependency-rules"', $html);
    }

    public function test_the_detail_hides_a_field_whose_visibility_rule_does_not_hold(): void
    {
        $container = self::getContainer();
        $container->get('test.xplaya.schema_synchronizer')->setFieldDependencies('Claim', $this->visibleRule());
        $detail = $container->get(EntityDetailPageController::class);

        // Un registro que nació antes de la regla: estado abierto, pero con un motivo guardado.
        $this->connection->executeStatement("INSERT INTO xplaya_claim (id, status, reason, created_at, modified_at, deleted) VALUES ('c-1', 'open', 'Dato viejo', NOW(), NOW(), 0)");
        $this->request();
        self::assertStringNotContainsString('datagrid-title">Reason', (string) $detail('Claim', 'c-1')->getContent());

        $this->connection->executeStatement("INSERT INTO xplaya_claim (id, status, reason, created_at, modified_at, deleted) VALUES ('c-2', 'rejected', 'Sin respaldo', NOW(), NOW(), 0)");
        $this->request();
        self::assertStringContainsString('datagrid-title">Reason', (string) $detail('Claim', 'c-2')->getContent());
    }

    private function claimWithLines(): void
    {
        $synchronizer = self::getContainer()->get('test.xplaya.schema_synchronizer');
        $synchronizer->createEntity('Line', 'line');
        $synchronizer->createRelation('Line', 'Claim', 'claim', 'lines', 'claim_id');
        $synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'lines', 'effect' => 'readonly', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['rejected']],
        ]);

        $this->connection->executeStatement("INSERT INTO xplaya_claim (id, status, created_at, modified_at, deleted) VALUES ('c-open', 'open', NOW(), NOW(), 0)");
        $this->connection->executeStatement("INSERT INTO xplaya_claim (id, status, created_at, modified_at, deleted) VALUES ('c-closed', 'rejected', NOW(), NOW(), 0)");
    }

    public function test_the_detail_shows_a_locked_related_panel_without_its_buttons(): void
    {
        $this->claimWithLines();
        $detail = self::getContainer()->get(EntityDetailPageController::class);

        $this->request();
        $open = (string) $detail('Claim', 'c-open')->getContent();
        self::assertStringContainsString('create-child-modal-lines', $open, 'abierto: el panel ofrece agregar');
        self::assertStringContainsString('attach-modal-lines', $open);
        self::assertStringNotContainsString('Esta relación está bloqueada', $open);

        $this->request();
        $closed = (string) $detail('Claim', 'c-closed')->getContent();
        self::assertStringContainsString('Esta relación está bloqueada', $closed);
        self::assertStringContainsString('Rechazado', $closed, 'el aviso nombra la condición con la etiqueta del valor');
        self::assertStringNotContainsString('create-child-modal-lines', $closed);
        self::assertStringNotContainsString('attach-modal-lines', $closed);
    }

    public function test_the_edit_screen_shows_related_panels_for_any_entity(): void
    {
        $this->claimWithLines();
        $edit = self::getContainer()->get(EntityEditPageController::class);

        $this->request();
        $plain = (string) $edit('Claim', 'c-open', $this->request())->getContent();
        self::assertStringContainsString('create-child-modal-lines', $plain, 'sin editableByDefault también hay paneles');
        self::assertStringContainsString('attach-modal-lines', $plain);

        self::getContainer()->get('test.xplaya.schema_synchronizer')->setEditableByDefault('Claim', true);

        $with = (string) $edit('Claim', 'c-open', $this->request())->getContent();
        self::assertStringContainsString('create-child-modal-lines', $with);
        self::assertStringContainsString('attach-modal-lines', $with);
    }

    public function test_the_dependencies_screen_offers_relations_as_targets_in_their_own_group(): void
    {
        $this->claimWithLines();
        $controller = self::getContainer()->get(SchemaEntityDependenciesPageController::class);

        $html = (string) $controller('Claim', $this->request())->getContent();

        self::assertStringContainsString('optgroup label="Registros relacionados"', $html);
        self::assertStringContainsString('value="lines"', $html);
    }
}
