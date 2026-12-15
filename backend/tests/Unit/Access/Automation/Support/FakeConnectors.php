<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation\Support;

use Xplaya\Core\Access\Connector\Connector;
use Xplaya\Core\Access\Connector\ConnectorAuthType;
use Xplaya\Core\Access\Connector\ConnectorNetwork;
use Xplaya\Core\Access\Connector\ConnectorOperation;
use Xplaya\Core\Access\Connector\OperationParam;
use Xplaya\Core\Access\Contract\ConnectorGatewayInterface;

/** One connector ("tickets") with one send operation, and room for more. */
final class FakeConnectors implements ConnectorGatewayInterface
{
    /** @var list<ConnectorOperation> */
    public array $extraOperations = [];

    public Connector $connector;

    public ConnectorOperation $operation;

    public function __construct()
    {
        $this->connector = new Connector('c1', 'tickets', 'Tickets', 'https://tickets.ejemplo.cl/api', ConnectorNetwork::Public, ConnectorAuthType::Bearer, null, null, true, null, [], 15, 6, true);
        $this->operation = new ConnectorOperation(
            'o1', 'c1', 'cambiarEstado', 'Cambiar estado', 'call', 'POST', '/tickets/{id}/estado', [],
            [['path' => 'estado', 'value' => '{estado}']],
            [new OperationParam('id', 'string', true), new OperationParam('estado', 'string', true)], [], 1,
        );
    }

    public function findConnectorByName(string $name): ?Connector
    {
        return $name === $this->connector->name ? $this->connector : null;
    }

    public function findConnector(string $id): ?Connector
    {
        return $id === $this->connector->id ? $this->connector : null;
    }

    public function findOperationsFor(string $connectorId): array
    {
        return [$this->operation, ...$this->extraOperations];
    }

    public function findEncryptedSecret(string $connectorId): ?string
    {
        return 'secreto';
    }

    public function insertConnector(Connector $connector, ?string $encryptedSecret): void
    {
    }

    public function updateConnector(Connector $connector): void
    {
    }

    public function setSecret(string $connectorId, ?string $encryptedSecret): void
    {
    }

    public function deleteConnector(string $id): void
    {
    }

    public function findAllConnectors(): array
    {
        return [$this->connector];
    }

    public function insertOperation(ConnectorOperation $operation): void
    {
    }

    public function updateOperation(ConnectorOperation $operation): void
    {
    }

    public function deleteOperation(string $id): void
    {
    }

    public function findOperation(string $id): ?ConnectorOperation
    {
        return $this->operation;
    }

    public function countOperationsByConnector(): array
    {
        return [];
    }
}
