<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Connector\Connector;
use Xplaya\Core\Access\Connector\ConnectorAuthType;
use Xplaya\Core\Access\Connector\ConnectorNetwork;
use Xplaya\Core\Access\Connector\ConnectorOperation;
use Xplaya\Core\Access\Connector\OperationParam;
use Xplaya\Core\Access\Connector\PullConfig;
use Xplaya\Core\Access\Contract\ConnectorGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/** Plain PDO over xplaya_connector and xplaya_connector_operation: small fixed-shape tables with no row ACL, written only through ConnectorAdministrator. */
final class PdoConnectorGateway implements ConnectorGatewayInterface
{
    private const COLUMNS = 'id, name, label, base_url, network, auth_type, auth_header_name, auth_username, (auth_secret IS NOT NULL) AS has_secret, test_path, static_headers, timeout_seconds, max_attempts, is_active';

    private const OPERATION_COLUMNS = 'id, connector_id, code, label, kind, method, path_template, query_template, body_template, params, success_codes, pull_config, sort_order';

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function insertConnector(Connector $connector, ?string $encryptedSecret): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->connectors()}
                (id, name, label, base_url, network, auth_type, auth_header_name, auth_username, auth_secret, test_path, static_headers, timeout_seconds, max_attempts, is_active, created_at, modified_at, deleted)
             VALUES (:id, :name, :label, :baseUrl, :network, :authType, :authHeaderName, :authUsername, :secret, :testPath, :staticHeaders, :timeout, :attempts, :isActive, NOW(), NOW(), 0)"
        );
        $stmt->execute(['id' => $connector->id, 'secret' => $encryptedSecret, ...$this->connectorValues($connector)]);
    }

    public function updateConnector(Connector $connector): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->connectors()}
             SET name = :name, label = :label, base_url = :baseUrl, network = :network, auth_type = :authType,
                 auth_header_name = :authHeaderName, auth_username = :authUsername, test_path = :testPath,
                 static_headers = :staticHeaders, timeout_seconds = :timeout, max_attempts = :attempts,
                 is_active = :isActive, modified_at = NOW()
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $connector->id, ...$this->connectorValues($connector)]);
    }

    public function setSecret(string $connectorId, ?string $encryptedSecret): void
    {
        $stmt = $this->pdo->prepare("UPDATE {$this->connectors()} SET auth_secret = :secret, modified_at = NOW() WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $connectorId, 'secret' => $encryptedSecret]);
    }

    public function findEncryptedSecret(string $connectorId): ?string
    {
        $stmt = $this->pdo->prepare("SELECT auth_secret FROM {$this->connectors()} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $connectorId]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function deleteConnector(string $id): void
    {
        $this->pdo->prepare("UPDATE {$this->operations()} SET deleted = 1, modified_at = NOW() WHERE connector_id = :id")->execute(['id' => $id]);
        $this->pdo->prepare("UPDATE {$this->connectors()} SET deleted = 1, modified_at = NOW() WHERE id = :id")->execute(['id' => $id]);
    }

    public function findConnector(string $id): ?Connector
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM {$this->connectors()} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrateConnector($row);
    }

    public function findConnectorByName(string $name): ?Connector
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM {$this->connectors()} WHERE name = :name AND deleted = 0");
        $stmt->execute(['name' => $name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrateConnector($row);
    }

    public function findAllConnectors(): array
    {
        $stmt = $this->pdo->query('SELECT ' . self::COLUMNS . " FROM {$this->connectors()} WHERE deleted = 0 ORDER BY name ASC, id ASC");

        return array_map($this->hydrateConnector(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function insertOperation(ConnectorOperation $operation): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->operations()}
                (id, connector_id, code, label, kind, method, path_template, query_template, body_template, params, success_codes, pull_config, sort_order, created_at, modified_at, deleted)
             VALUES (:id, :connectorId, :code, :label, :kind, :method, :pathTemplate, :query, :body, :params, :successCodes, :pullConfig, :sortOrder, NOW(), NOW(), 0)"
        );
        $stmt->execute(['id' => $operation->id, 'connectorId' => $operation->connectorId, ...$this->operationValues($operation)]);
    }

    public function updateOperation(ConnectorOperation $operation): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->operations()}
             SET code = :code, label = :label, kind = :kind, method = :method, path_template = :pathTemplate,
                 query_template = :query, body_template = :body, params = :params, success_codes = :successCodes, pull_config = :pullConfig,
                 sort_order = :sortOrder, modified_at = NOW()
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $operation->id, ...$this->operationValues($operation)]);
    }

    public function deleteOperation(string $id): void
    {
        $this->pdo->prepare("UPDATE {$this->operations()} SET deleted = 1, modified_at = NOW() WHERE id = :id")->execute(['id' => $id]);
    }

    public function findOperation(string $id): ?ConnectorOperation
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::OPERATION_COLUMNS . " FROM {$this->operations()} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrateOperation($row);
    }

    public function findOperationsFor(string $connectorId): array
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::OPERATION_COLUMNS . " FROM {$this->operations()} WHERE connector_id = :id AND deleted = 0 ORDER BY sort_order ASC, code ASC, id ASC");
        $stmt->execute(['id' => $connectorId]);

        return array_map($this->hydrateOperation(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function countOperationsByConnector(): array
    {
        $stmt = $this->pdo->query("SELECT connector_id, COUNT(*) AS total FROM {$this->operations()} WHERE deleted = 0 GROUP BY connector_id");
        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(string) $row['connector_id']] = (int) $row['total'];
        }

        return $counts;
    }

    /** @return array<string, mixed> */
    private function connectorValues(Connector $c): array
    {
        return [
            'name' => $c->name,
            'label' => $c->label,
            'baseUrl' => $c->baseUrl,
            'network' => $c->network->value,
            'authType' => $c->authType->value,
            'authHeaderName' => $c->authHeaderName,
            'authUsername' => $c->authUsername,
            'testPath' => $c->testPath,
            'staticHeaders' => $c->staticHeaders === [] ? null : json_encode($c->staticHeaders, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'timeout' => $c->timeoutSeconds,
            'attempts' => $c->maxAttempts,
            'isActive' => $c->isActive ? 1 : 0,
        ];
    }

    /** @return array<string, mixed> */
    private function operationValues(ConnectorOperation $o): array
    {
        return [
            'code' => $o->code,
            'label' => $o->label,
            'kind' => $o->kind,
            'method' => $o->method,
            'pathTemplate' => $o->pathTemplate,
            'query' => $o->query === [] ? null : json_encode($o->query, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'body' => $o->body === [] ? null : json_encode($o->body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'params' => $o->params === [] ? null : json_encode(array_map(
                static fn (OperationParam $p): array => ['name' => $p->name, 'type' => $p->type, 'required' => $p->required],
                $o->params,
            ), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'successCodes' => $o->successCodes === [] ? null : implode(',', $o->successCodes),
            'pullConfig' => $o->pull?->toJson(),
            'sortOrder' => $o->sortOrder,
        ];
    }

    /** @param array<string, mixed> $row */
    private function hydrateConnector(array $row): Connector
    {
        return new Connector(
            (string) $row['id'],
            (string) $row['name'],
            (string) $row['label'],
            (string) $row['base_url'],
            ConnectorNetwork::tryFrom((string) $row['network']) ?? ConnectorNetwork::Public,
            ConnectorAuthType::tryFrom((string) $row['auth_type']) ?? ConnectorAuthType::None,
            $row['auth_header_name'] !== null ? (string) $row['auth_header_name'] : null,
            $row['auth_username'] !== null ? (string) $row['auth_username'] : null,
            (bool) $row['has_secret'],
            $row['test_path'] !== null ? (string) $row['test_path'] : null,
            $this->decodeList($row['static_headers']),
            (int) $row['timeout_seconds'],
            (int) $row['max_attempts'],
            (bool) $row['is_active'],
        );
    }

    /** @param array<string, mixed> $row */
    private function hydrateOperation(array $row): ConnectorOperation
    {
        $params = array_map(
            static fn (array $p): OperationParam => new OperationParam((string) $p['name'], (string) ($p['type'] ?? 'string'), (bool) ($p['required'] ?? true)),
            $this->decodeList($row['params']),
        );
        $codes = $row['success_codes'] === null || $row['success_codes'] === ''
            ? []
            : array_map('intval', explode(',', (string) $row['success_codes']));

        return new ConnectorOperation(
            (string) $row['id'],
            (string) $row['connector_id'],
            (string) $row['code'],
            (string) $row['label'],
            (string) $row['kind'],
            (string) $row['method'],
            (string) $row['path_template'],
            $this->decodeList($row['query_template']),
            $this->decodeList($row['body_template']),
            $params,
            $codes,
            (int) $row['sort_order'],
            $this->hydratePull($row['pull_config'] ?? null),
        );
    }

    private function hydratePull(mixed $json): ?PullConfig
    {
        if (!is_string($json) || $json === '') {
            return null;
        }
        $problems = [];

        return PullConfig::fromJson($json, $problems);
    }

    /** @return list<array<string, mixed>> */
    private function decodeList(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function connectors(): string
    {
        return $this->naming->physical('connector');
    }

    private function operations(): string
    {
        return $this->naming->physical('connector_operation');
    }
}
