<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Connector\Connector;
use Xplaya\Core\Access\Connector\ConnectorOperation;

/**
 * Storage of the connectors to external systems and their operations
 * (xplaya_connector, xplaya_connector_operation). Configuration written only
 * through ConnectorAdministrator: small tables with no row ACL.
 *
 * The secret is kept apart from the Connector object on purpose: nothing that
 * lists or shows connectors can leak it by accident.
 */
interface ConnectorGatewayInterface
{
    public function insertConnector(Connector $connector, ?string $encryptedSecret): void;

    /** Everything but the secret, which only setSecret() changes. */
    public function updateConnector(Connector $connector): void;

    /** Null removes the saved secret. */
    public function setSecret(string $connectorId, ?string $encryptedSecret): void;

    /** The secret as stored (still encrypted), or null when there is none. */
    public function findEncryptedSecret(string $connectorId): ?string;

    /** Soft delete of the connector and of its operations. */
    public function deleteConnector(string $id): void;

    public function findConnector(string $id): ?Connector;

    public function findConnectorByName(string $name): ?Connector;

    /** @return list<Connector> By name. */
    public function findAllConnectors(): array;

    public function insertOperation(ConnectorOperation $operation): void;

    public function updateOperation(ConnectorOperation $operation): void;

    /** Soft delete. */
    public function deleteOperation(string $id): void;

    public function findOperation(string $id): ?ConnectorOperation;

    /** @return list<ConnectorOperation> In order. */
    public function findOperationsFor(string $connectorId): array;

    /** @return array<string, int> connector id => how many operations it has */
    public function countOperationsByConnector(): array;
}
