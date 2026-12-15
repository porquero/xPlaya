<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Connector\Connector;
use Xplaya\Core\Access\Connector\ConnectorAuthType;
use Xplaya\Core\Access\Connector\ConnectorNetwork;
use Xplaya\Core\Access\Connector\ConnectorOperation;
use Xplaya\Core\Access\Connector\InvalidConnectorException;
use Xplaya\Core\Access\Connector\OperationParam;
use Xplaya\Core\Access\Connector\OperationRenderer;

final class OperationRendererTest extends TestCase
{
    private function connector(ConnectorAuthType $auth = ConnectorAuthType::None): Connector
    {
        return new Connector('c1', 'externo', 'Externo', 'https://api.ejemplo.cl/v1', ConnectorNetwork::Public, $auth, 'X-Key', 'usuario', $auth->needsSecret(), null, [['name' => 'X-Origen', 'value' => 'xplaya']], 15, 6, true);
    }

    private function operation(string $method, string $path, array $query, array $body, array $params): ConnectorOperation
    {
        return new ConnectorOperation('o1', 'c1', 'op', 'Op', 'call', $method, $path, $query, $body, $params, [], 1);
    }

    public function test_path_values_are_url_encoded_and_query_is_built(): void
    {
        $op = $this->operation('GET', '/items/{id}', [['name' => 'estado', 'value' => '{estado}'], ['name' => 'origen', 'value' => 'app-{id}']], [], [new OperationParam('id', 'string', true), new OperationParam('estado', 'string', false)]);

        $request = (new OperationRenderer())->render($this->connector(), $op, ['id' => 'a/b c', 'estado' => 'abierto'], null);

        self::assertSame('https://api.ejemplo.cl/v1/items/a%2Fb%20c?estado=abierto&origen=app-a%2Fb%20c', $request->url);
        self::assertNull($request->body);
        self::assertSame('xplaya', $request->headers['X-Origen']);
    }

    public function test_an_absent_optional_query_value_is_not_sent(): void
    {
        $op = $this->operation('GET', '/items', [['name' => 'estado', 'value' => '{estado}']], [], [new OperationParam('estado', 'string', false)]);

        $request = (new OperationRenderer())->render($this->connector(), $op, [], null);

        self::assertSame('https://api.ejemplo.cl/v1/items', $request->url);
    }

    public function test_the_body_keeps_types_and_builds_levels(): void
    {
        $op = $this->operation('POST', '/items', [], [
            ['path' => 'cantidad', 'value' => '{cantidad}'],
            ['path' => 'activo', 'value' => '{activo}'],
            ['path' => 'recurso.id', 'value' => '{id}'],
            ['path' => 'recurso.titulo', 'value' => 'Caso {id}'],
        ], [new OperationParam('cantidad', 'number', true), new OperationParam('activo', 'boolean', true), new OperationParam('id', 'string', true)]);

        $request = (new OperationRenderer())->render($this->connector(), $op, ['cantidad' => '3', 'activo' => 'false', 'id' => '77'], null);

        self::assertSame(['cantidad' => 3, 'activo' => false, 'recurso' => ['id' => '77', 'titulo' => 'Caso 77']], json_decode((string) $request->body, true));
        self::assertSame('application/json', $request->headers['Content-Type']);
    }

    public function test_missing_required_and_unknown_and_wrong_typed_values_are_all_reported(): void
    {
        $op = $this->operation('GET', '/items/{id}', [], [], [new OperationParam('id', 'string', true), new OperationParam('n', 'number', false)]);

        try {
            (new OperationRenderer())->render($this->connector(), $op, ['n' => 'abc', 'x' => '1'], null);
            self::fail('Expected a problem list.');
        } catch (InvalidConnectorException $e) {
            self::assertCount(3, $e->problems);
        }
    }

    public function test_each_auth_type_sets_its_header_and_marks_it_secret(): void
    {
        $op = $this->operation('GET', '/x', [], [], []);

        $bearer = (new OperationRenderer())->render($this->connector(ConnectorAuthType::Bearer), $op, [], 'tok');
        self::assertSame('Bearer tok', $bearer->headers['Authorization']);

        $apiKey = (new OperationRenderer())->render($this->connector(ConnectorAuthType::ApiKey), $op, [], 'clave');
        self::assertSame('clave', $apiKey->headers['X-Key']);
        self::assertSame(['X-Key'], $apiKey->secretHeaders);

        $basic = (new OperationRenderer())->render($this->connector(ConnectorAuthType::Basic), $op, [], 'pw');
        self::assertSame('Basic ' . base64_encode('usuario:pw'), $basic->headers['Authorization']);
        self::assertSame('••••••••', $basic->maskedHeaders()['Authorization']);
    }

    public function test_a_connector_that_needs_a_secret_refuses_to_render_without_one(): void
    {
        $op = $this->operation('GET', '/x', [], [], []);

        $this->expectException(InvalidConnectorException::class);
        (new OperationRenderer())->render($this->connector(ConnectorAuthType::Bearer), $op, [], null);
    }
}
