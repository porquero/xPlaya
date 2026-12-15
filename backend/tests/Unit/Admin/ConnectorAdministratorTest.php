<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Connector\Connector;
use Xplaya\Core\Access\Connector\ConnectorNetwork;
use Xplaya\Core\Access\Connector\ConnectorOperation;
use Xplaya\Core\Access\Connector\InvalidConnectorException;
use Xplaya\Core\Access\Connector\OutboundRequest;
use Xplaya\Core\Access\Connector\OutboundResponse;
use Xplaya\Core\Access\Contract\ConnectorGatewayInterface;
use Xplaya\Core\Access\Contract\HttpCallerInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;
use Xplaya\Core\Admin\ConnectorAdministrator;

final class ConnectorAdministratorTest extends TestCase
{
    private InMemoryConnectors $store;

    private RecordingCaller $caller;

    private ConnectorAdministrator $admin;

    protected function setUp(): void
    {
        $this->store = new InMemoryConnectors();
        $this->caller = new RecordingCaller();
        $this->admin = new ConnectorAdministrator($this->store, new ReversingCipher(), $this->caller, new CountingIds());
    }

    private function create(string $name = 'externo', string $url = 'https://api.ejemplo.cl/v1', string $network = 'public', string $auth = 'bearer', ?string $secret = 'tok-123', bool $platformAdmin = false): string
    {
        return $this->admin->createConnector($name, 'Sistema externo', $url, $network, $auth, $auth === 'apiKey' ? 'X-API-Key' : null, $auth === 'basic' ? 'usuario' : null, $secret, '/health', null, 15, 6, true, $platformAdmin);
    }

    private function operation(string $connectorId, string $method = 'GET', string $path = '/items/{id}', string $params = "id,string\nestado,string,optional"): string
    {
        return $this->admin->createOperation($connectorId, 'leer', 'Leer', $method, $path, $params, "estado={estado}", '', '');
    }

    public function test_a_public_connector_must_use_https(): void
    {
        $this->expectException(InvalidConnectorException::class);
        $this->create(url: 'http://api.ejemplo.cl');
    }

    public function test_a_private_connector_needs_a_platform_administrator(): void
    {
        try {
            $this->create(url: 'http://10.0.0.5:8080', network: 'private');
            self::fail('A delegated manager must not declare a private connector.');
        } catch (InvalidConnectorException $e) {
            self::assertStringContainsString('administrador de la plataforma', implode(' ', $e->problems));
        }

        $id = $this->create(url: 'http://10.0.0.5:8080', network: 'private', platformAdmin: true);
        self::assertSame(ConnectorNetwork::Private, $this->admin->find($id)->network);
    }

    public function test_a_delegated_manager_cannot_move_a_private_connector(): void
    {
        $id = $this->create(url: 'http://10.0.0.5', network: 'private', platformAdmin: true);

        $this->expectException(InvalidConnectorException::class);
        $this->admin->updateConnector($id, 'Otro', 'http://10.0.0.99', 'private', 'bearer', null, null, null, null, null, 15, 6, true, false);
    }

    public function test_a_delegated_manager_can_edit_other_things_of_a_private_connector(): void
    {
        $id = $this->create(url: 'http://10.0.0.5', network: 'private', platformAdmin: true);

        $this->admin->updateConnector($id, 'Renombrado', 'http://10.0.0.5', 'private', 'bearer', null, null, null, null, null, 20, 3, true, false);

        self::assertSame('Renombrado', $this->admin->find($id)->label);
        self::assertSame(20, $this->admin->find($id)->timeoutSeconds);
    }

    public function test_the_address_cannot_carry_credentials_or_a_query(): void
    {
        foreach (['https://user:pw@api.ejemplo.cl', 'https://api.ejemplo.cl/v1?x=1', 'https://api.ejemplo.cl/#a'] as $url) {
            try {
                $this->create(url: $url);
                self::fail('Accepted ' . $url);
            } catch (InvalidConnectorException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_names_are_unique_and_validated(): void
    {
        $this->create();

        $this->expectException(InvalidConnectorException::class);
        $this->create();
    }

    public function test_the_secret_is_stored_encrypted_and_never_returned(): void
    {
        $id = $this->create(secret: 'tok-123');

        self::assertSame(strrev('tok-123'), $this->store->secrets[$id]);
        self::assertTrue($this->admin->find($id)->hasSecret);
        self::assertStringNotContainsString('tok-123', serialize($this->admin->find($id)));
    }

    public function test_a_secret_is_required_when_the_auth_needs_one(): void
    {
        $this->expectException(InvalidConnectorException::class);
        $this->create(secret: '');
    }

    public function test_a_blank_secret_on_edit_keeps_the_saved_one(): void
    {
        $id = $this->create(secret: 'tok-123');

        $this->admin->updateConnector($id, 'Nuevo nombre', 'https://api.ejemplo.cl/v1', 'public', 'bearer', null, null, '', null, null, 15, 6, true, false);

        self::assertSame(strrev('tok-123'), $this->store->secrets[$id]);
    }

    public function test_changing_the_auth_type_to_none_drops_the_secret(): void
    {
        $id = $this->create(secret: 'tok-123');

        $this->admin->updateConnector($id, 'Sin login', 'https://api.ejemplo.cl/v1', 'public', 'none', null, null, '', null, null, 15, 6, true, false);

        self::assertArrayNotHasKey($id, $this->store->secrets);
    }

    public function test_reserved_headers_cannot_be_set_by_hand(): void
    {
        $this->expectException(InvalidConnectorException::class);
        $this->admin->createConnector('externo', 'Externo', 'https://api.ejemplo.cl', 'public', 'none', null, null, null, null, "Authorization: Bearer x", 15, 6, true, false);
    }

    private const PULL = '{"schedule":"*/5 * * * *","itemsPath":"data","entity":"Ticket","externalIdField":"codigoExterno","externalIdPath":"id","mapping":[{"field":"name","path":"titulo"}]}';

    public function test_a_scheduled_read_is_saved_with_its_configuration(): void
    {
        $id = $this->create();

        $opId = $this->admin->createOperation($id, 'traer', 'Traer', 'GET', '/tickets', '', '', '', '', 'pull', self::PULL);

        $saved = $this->admin->findOperation($opId);
        self::assertTrue($saved->isPull());
        self::assertSame('Ticket', $saved->pull?->entity);
    }

    public function test_a_scheduled_read_must_be_a_get_without_parameters_and_have_a_valid_configuration(): void
    {
        $id = $this->create();

        foreach ([
            ['POST', '/tickets', '', self::PULL],
            ['GET', '/tickets/{id}', 'id,string', self::PULL],
            ['GET', '/tickets', '', '{"schedule":""}'],
            ['GET', '/tickets', '', 'no es json'],
        ] as $i => [$method, $path, $params, $config]) {
            try {
                $this->admin->createOperation($id, 'traer' . $i, 'Traer', $method, $path, $params, '', '', '', 'pull', $config);
                self::fail('Should have been rejected: ' . $i);
            } catch (InvalidConnectorException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_an_operation_may_only_use_declared_parameters(): void
    {
        $id = $this->create();

        $this->expectException(InvalidConnectorException::class);
        $this->admin->createOperation($id, 'leer', 'Leer', 'GET', '/items/{id}', 'otro,string', '', '', '');
    }

    public function test_a_path_parameter_cannot_be_optional(): void
    {
        $id = $this->create();

        $this->expectException(InvalidConnectorException::class);
        $this->admin->createOperation($id, 'leer', 'Leer', 'GET', '/items/{id}', 'id,string,optional', '', '', '');
    }

    public function test_a_get_operation_cannot_have_a_body(): void
    {
        $id = $this->create();

        $this->expectException(InvalidConnectorException::class);
        $this->admin->createOperation($id, 'leer', 'Leer', 'GET', '/items', 'a,string', '', 'a={a}', '');
    }

    public function test_body_paths_cannot_be_both_value_and_group(): void
    {
        $id = $this->create();

        $this->expectException(InvalidConnectorException::class);
        $this->admin->createOperation($id, 'crear', 'Crear', 'POST', '/items', 'a,string', '', "x=1\nx.y={a}", '');
    }

    public function test_a_path_cannot_hold_an_absolute_address(): void
    {
        $id = $this->create();

        $this->expectException(InvalidConnectorException::class);
        $this->admin->createOperation($id, 'crear', 'Crear', 'POST', '/https://malo.example/x', '', '', '', '');
    }

    public function test_operation_codes_are_unique_within_a_connector(): void
    {
        $id = $this->create();
        $this->operation($id);

        $this->expectException(InvalidConnectorException::class);
        $this->operation($id);
    }

    public function test_preview_renders_without_sending_and_hides_the_secret(): void
    {
        $id = $this->create(secret: 'tok-123');
        $op = $this->operation($id);

        $request = $this->admin->previewOperation($op, ['id' => 'a b', 'estado' => 'abierto']);

        self::assertSame('https://api.ejemplo.cl/v1/items/a%20b?estado=abierto', $request->url);
        self::assertSame('Bearer tok-123', $request->headers['Authorization']);
        self::assertSame('••••••••', $request->maskedHeaders()['Authorization']);
        self::assertSame([], $this->caller->sent);
    }

    public function test_only_get_operations_can_be_sent_as_a_test(): void
    {
        $id = $this->create();
        $post = $this->admin->createOperation($id, 'crear', 'Crear', 'POST', '/items', 'a,string', '', 'a={a}', '');

        try {
            $this->admin->sendOperationTest($post, ['a' => '1']);
            self::fail('A POST must not be sent as a test.');
        } catch (InvalidConnectorException) {
            self::assertSame([], $this->caller->sent);
        }

        $get = $this->operation($id);
        $result = $this->admin->sendOperationTest($get, ['id' => '7']);
        self::assertCount(1, $this->caller->sent);
        self::assertSame(200, $result['response']->statusCode);
    }

    public function test_connection_test_calls_the_test_path_with_the_login(): void
    {
        $id = $this->create(secret: 'tok-123');

        $response = $this->admin->testConnection($id);

        self::assertSame(200, $response->statusCode);
        self::assertSame('https://api.ejemplo.cl/v1/health', $this->caller->sent[0]->url);
        self::assertSame('Bearer tok-123', $this->caller->sent[0]->headers['Authorization']);
    }

    public function test_an_unreadable_secret_asks_to_enter_it_again(): void
    {
        $id = $this->create();
        $this->store->secrets[$id] = '';
        $this->store->unreadable = true;

        $this->expectException(InvalidConnectorException::class);
        $this->admin->testConnection($id);
    }

    public function test_deleting_a_connector_deletes_its_operations(): void
    {
        $id = $this->create();
        $this->operation($id);

        $this->admin->deleteConnector($id);

        self::assertSame([], $this->admin->operationsFor($id));
    }
}

final class CountingIds implements IdGeneratorInterface
{
    private int $n = 0;

    public function generate(): string
    {
        return 'id' . (++$this->n);
    }
}

final class ReversingCipher implements SecretCipherInterface
{
    public function encrypt(string $plain): string
    {
        return strrev($plain);
    }

    public function decrypt(string $stored): ?string
    {
        return $stored === '' ? null : strrev($stored);
    }
}

final class RecordingCaller implements HttpCallerInterface
{
    /** @var list<OutboundRequest> */
    public array $sent = [];

    public function send(OutboundRequest $request): OutboundResponse
    {
        $this->sent[] = $request;

        return new OutboundResponse(200, '{"ok":true}', 5);
    }
}

final class InMemoryConnectors implements ConnectorGatewayInterface
{
    /** @var array<string, Connector> */
    public array $connectors = [];

    /** @var array<string, ConnectorOperation> */
    public array $operations = [];

    /** @var array<string, string> */
    public array $secrets = [];

    public bool $unreadable = false;

    public function insertConnector(Connector $connector, ?string $encryptedSecret): void
    {
        $this->connectors[$connector->id] = $connector;
        if ($encryptedSecret !== null) {
            $this->secrets[$connector->id] = $encryptedSecret;
        }
    }

    public function updateConnector(Connector $connector): void
    {
        $this->connectors[$connector->id] = $connector->withSecretFlag(isset($this->secrets[$connector->id]));
    }

    public function setSecret(string $connectorId, ?string $encryptedSecret): void
    {
        if ($encryptedSecret === null) {
            unset($this->secrets[$connectorId]);
        } else {
            $this->secrets[$connectorId] = $encryptedSecret;
        }
        if (isset($this->connectors[$connectorId])) {
            $this->connectors[$connectorId] = $this->connectors[$connectorId]->withSecretFlag($encryptedSecret !== null);
        }
    }

    public function findEncryptedSecret(string $connectorId): ?string
    {
        return $this->secrets[$connectorId] ?? null;
    }

    public function deleteConnector(string $id): void
    {
        unset($this->connectors[$id]);
        foreach ($this->operations as $opId => $op) {
            if ($op->connectorId === $id) {
                unset($this->operations[$opId]);
            }
        }
    }

    public function findConnector(string $id): ?Connector
    {
        return $this->connectors[$id] ?? null;
    }

    public function findConnectorByName(string $name): ?Connector
    {
        foreach ($this->connectors as $c) {
            if ($c->name === $name) {
                return $c;
            }
        }

        return null;
    }

    public function findAllConnectors(): array
    {
        return array_values($this->connectors);
    }

    public function insertOperation(ConnectorOperation $operation): void
    {
        $this->operations[$operation->id] = $operation;
    }

    public function updateOperation(ConnectorOperation $operation): void
    {
        $this->operations[$operation->id] = $operation;
    }

    public function deleteOperation(string $id): void
    {
        unset($this->operations[$id]);
    }

    public function findOperation(string $id): ?ConnectorOperation
    {
        return $this->operations[$id] ?? null;
    }

    public function findOperationsFor(string $connectorId): array
    {
        return array_values(array_filter($this->operations, static fn (ConnectorOperation $o): bool => $o->connectorId === $connectorId));
    }

    public function countOperationsByConnector(): array
    {
        $counts = [];
        foreach ($this->operations as $o) {
            $counts[$o->connectorId] = ($counts[$o->connectorId] ?? 0) + 1;
        }

        return $counts;
    }
}
