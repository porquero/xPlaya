<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Connector\Connector;
use Xplaya\Core\Access\Connector\ConnectorAuthType;
use Xplaya\Core\Access\Connector\ConnectorNetwork;
use Xplaya\Core\Access\Connector\ConnectorOperation;
use Xplaya\Core\Access\Connector\InvalidConnectorException;
use Xplaya\Core\Access\Connector\OperationParam;
use Xplaya\Core\Access\Connector\OperationRenderer;
use Xplaya\Core\Access\Connector\OutboundRequest;
use Xplaya\Core\Access\Connector\OutboundResponse;
use Xplaya\Core\Access\Connector\PullConfig;
use Xplaya\Core\Access\Contract\ConnectorGatewayInterface;
use Xplaya\Core\Access\Contract\HttpCallerInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\ScheduleCalculatorInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;

/**
 * The only way a connector or one of its operations gets saved. It checks the
 * shape, that the name is free, that an address obeys the network the
 * connector was declared for, and that every `{marker}` of an operation names a
 * parameter it declares - so a mistake is refused when it is saved and not the
 * first time a rule calls out.
 *
 * Two lines are drawn on purpose:
 *  - the credential is write-only: it is encrypted on the way in and nothing
 *    here ever returns it;
 *  - only a platform administrator can declare a connector private or change
 *    the address of one that is, because that is what lets xPlaya reach the
 *    internal network.
 *
 * No Symfony imports.
 */
final class ConnectorAdministrator
{
    public const MAX_LABEL_LENGTH = 150;

    public const MAX_URL_LENGTH = 500;

    public const MAX_SECRET_LENGTH = 2000;

    public const MAX_TIMEOUT_SECONDS = 60;

    public const MAX_ATTEMPTS = 10;

    public const MAX_STATIC_HEADERS = 10;

    public const MAX_PARAMS = 30;

    public const MAX_QUERY_LINES = 20;

    public const MAX_BODY_LINES = 50;

    private const RE_NAME = '/^[a-z][a-zA-Z0-9]{0,59}$/';

    private const RE_HEADER_NAME = '/^[A-Za-z][A-Za-z0-9-]{0,59}$/';

    private const RE_PARAM = '/^[a-zA-Z][a-zA-Z0-9]{0,39}$/';

    private const RE_QUERY_NAME = '/^[A-Za-z0-9_.\-\[\]]{1,60}$/';

    private const RE_BODY_SEGMENT = '/^[A-Za-z_][A-Za-z0-9_-]{0,59}$/';

    /** Headers an administrator cannot set by hand: the connector or the sender owns them. */
    private const RESERVED_HEADERS = [
        'authorization', 'proxy-authorization', 'host', 'content-length', 'content-type', 'cookie',
        'transfer-encoding', 'connection', 'idempotency-key', 'accept',
    ];

    public function __construct(
        private readonly ConnectorGatewayInterface $connectors,
        private readonly SecretCipherInterface $cipher,
        private readonly HttpCallerInterface $caller,
        private readonly IdGeneratorInterface $ids,
        private readonly OperationRenderer $renderer = new OperationRenderer(),
        private readonly ?ScheduleCalculatorInterface $schedules = null,
        private readonly ?EntityMetaProviderInterface $entities = null,
    ) {
    }

    // ------------------------------------------------------------------ connectors

    /**
     * @param ?string $secret the token, key or password; never returned afterwards
     * @return string the id of the new connector
     * @throws InvalidConnectorException lists every problem found
     */
    public function createConnector(
        string $name,
        string $label,
        string $baseUrl,
        string $network,
        string $authType,
        ?string $authHeaderName,
        ?string $authUsername,
        ?string $secret,
        ?string $testPath,
        ?string $staticHeadersText,
        int $timeoutSeconds,
        int $maxAttempts,
        bool $isActive,
        bool $isPlatformAdmin,
    ): string {
        $name = trim($name);
        $problems = [];

        if (preg_match(self::RE_NAME, $name) !== 1) {
            $problems[] = 'El nombre debe empezar con minúscula y usar solo letras y dígitos (por ejemplo "codigoAzul"), máximo 60 caracteres.';
        } elseif ($this->connectors->findConnectorByName($name) !== null) {
            $problems[] = sprintf('Ya existe un conector llamado "%s".', $name);
        }

        $connector = $this->build($this->ids->generate(), $name, $label, $baseUrl, $network, $authType, $authHeaderName, $authUsername, $testPath, $staticHeadersText, $timeoutSeconds, $maxAttempts, $isActive, false, $problems);

        if ($connector !== null && $connector->network === ConnectorNetwork::Private && !$isPlatformAdmin) {
            $problems[] = 'Solo un administrador de la plataforma puede declarar un conector de red privada.';
        }

        $secret = $secret === null ? '' : trim($secret);
        if ($connector !== null && $connector->authType->needsSecret()) {
            $problems = [...$problems, ...$this->secretProblems($secret, true)];
        }

        if ($problems !== [] || $connector === null) {
            throw new InvalidConnectorException($problems);
        }

        $encrypted = $connector->authType->needsSecret() ? $this->cipher->encrypt($secret) : null;
        $this->connectors->insertConnector($connector->withSecretFlag($encrypted !== null), $encrypted);

        return $connector->id;
    }

    /**
     * The name never changes: rules refer to it. A blank $secret keeps the saved one.
     *
     * @throws \LogicException when there is no such connector
     * @throws InvalidConnectorException
     */
    public function updateConnector(
        string $id,
        string $label,
        string $baseUrl,
        string $network,
        string $authType,
        ?string $authHeaderName,
        ?string $authUsername,
        ?string $secret,
        ?string $testPath,
        ?string $staticHeadersText,
        int $timeoutSeconds,
        int $maxAttempts,
        bool $isActive,
        bool $isPlatformAdmin,
    ): void {
        $existing = $this->find($id);
        $problems = [];

        $connector = $this->build($id, $existing->name, $label, $baseUrl, $network, $authType, $authHeaderName, $authUsername, $testPath, $staticHeadersText, $timeoutSeconds, $maxAttempts, $isActive, $existing->hasSecret, $problems);

        if ($connector !== null && !$isPlatformAdmin) {
            $touchesPrivate = $existing->network === ConnectorNetwork::Private || $connector->network === ConnectorNetwork::Private;
            $moved = $existing->network !== $connector->network || $existing->baseUrl !== $connector->baseUrl;
            if ($touchesPrivate && $moved) {
                $problems[] = 'Solo un administrador de la plataforma puede declarar un conector de red privada o cambiar su dirección.';
            }
        }

        $secret = $secret === null ? '' : trim($secret);
        $newSecret = null;
        if ($connector !== null && $connector->authType->needsSecret()) {
            // A different way of logging in needs its own credential; the same one can be kept.
            $mustWrite = !$existing->hasSecret || $existing->authType !== $connector->authType;
            $problems = [...$problems, ...$this->secretProblems($secret, $mustWrite)];
            $newSecret = $secret !== '' ? $secret : null;
        }

        if ($problems !== [] || $connector === null) {
            throw new InvalidConnectorException($problems);
        }

        $this->connectors->updateConnector($connector);
        if (!$connector->authType->needsSecret()) {
            $this->connectors->setSecret($id, null);
        } elseif ($newSecret !== null) {
            $this->connectors->setSecret($id, $this->cipher->encrypt($newSecret));
        }
    }

    /** @throws \LogicException */
    public function deleteConnector(string $id): void
    {
        $this->find($id);
        $this->connectors->deleteConnector($id);
    }

    /** @throws \LogicException */
    public function find(string $id): Connector
    {
        return $this->connectors->findConnector($id) ?? throw new \LogicException(sprintf('No existe el conector "%s".', $id));
    }

    /** @return list<Connector> */
    public function all(): array
    {
        return $this->connectors->findAllConnectors();
    }

    /** @return array<string, int> connector id => how many operations it has */
    public function operationCounts(): array
    {
        return $this->connectors->countOperationsByConnector();
    }

    /**
     * Calls the connector's test path (or its root) with GET and reports what
     * came back: enough to know the address, the certificate, the network
     * rules and the credential all work. Sends nothing but the headers.
     *
     * @throws \LogicException when there is no such connector
     * @throws InvalidConnectorException when the saved credential cannot be read
     */
    public function testConnection(string $id): OutboundResponse
    {
        $connector = $this->find($id);
        $request = $this->renderer->plainGet($connector, $connector->testPath ?? '/', $this->secretFor($connector));

        return $this->caller->send($request);
    }

    // ------------------------------------------------------------------ operations

    /** @return list<ConnectorOperation> */
    public function operationsFor(string $connectorId): array
    {
        return $this->connectors->findOperationsFor($connectorId);
    }

    /** @throws \LogicException */
    public function findOperation(string $id): ConnectorOperation
    {
        return $this->connectors->findOperation($id) ?? throw new \LogicException(sprintf('No existe la operación "%s".', $id));
    }

    /**
     * @return string the id of the new operation
     * @throws \LogicException when the connector does not exist
     * @throws InvalidConnectorException lists every problem found
     */
    public function createOperation(
        string $connectorId,
        string $code,
        string $label,
        string $method,
        string $pathTemplate,
        string $paramsText,
        string $queryText,
        string $bodyText,
        string $successCodesText,
        string $kind = ConnectorOperation::KIND_CALL,
        string $pullConfigText = '',
    ): string {
        $this->find($connectorId);
        $code = trim($code);
        $problems = [];

        if (preg_match(self::RE_NAME, $code) !== 1) {
            $problems[] = 'El código debe empezar con minúscula y usar solo letras y dígitos (por ejemplo "actualizarEstado"), máximo 60 caracteres.';
        } else {
            foreach ($this->connectors->findOperationsFor($connectorId) as $other) {
                if ($other->code === $code) {
                    $problems[] = sprintf('Este conector ya tiene una operación "%s".', $code);
                }
            }
        }

        $operation = $this->buildOperation($this->ids->generate(), $connectorId, $code, $label, $method, $pathTemplate, $paramsText, $queryText, $bodyText, $successCodesText, count($this->connectors->findOperationsFor($connectorId)) + 1, $kind, $pullConfigText, $problems);
        if ($problems !== [] || $operation === null) {
            throw new InvalidConnectorException($problems);
        }

        $this->connectors->insertOperation($operation);

        return $operation->id;
    }

    /**
     * The code never changes: rules refer to it.
     *
     * @throws \LogicException
     * @throws InvalidConnectorException
     */
    public function updateOperation(
        string $id,
        string $label,
        string $method,
        string $pathTemplate,
        string $paramsText,
        string $queryText,
        string $bodyText,
        string $successCodesText,
        string $pullConfigText = '',
    ): void {
        $existing = $this->findOperation($id);
        $problems = [];
        $operation = $this->buildOperation($id, $existing->connectorId, $existing->code, $label, $method, $pathTemplate, $paramsText, $queryText, $bodyText, $successCodesText, $existing->sortOrder, $existing->kind, $pullConfigText, $problems);
        if ($problems !== [] || $operation === null) {
            throw new InvalidConnectorException($problems);
        }

        $this->connectors->updateOperation($operation);
    }

    /** @throws \LogicException */
    public function deleteOperation(string $id): void
    {
        $this->findOperation($id);
        $this->connectors->deleteOperation($id);
    }

    /**
     * What the operation would send for these values, without sending it.
     *
     * @param array<string, mixed> $values
     * @throws \LogicException
     * @throws InvalidConnectorException when the values do not fit
     */
    public function previewOperation(string $operationId, array $values): OutboundRequest
    {
        $operation = $this->findOperation($operationId);
        $connector = $this->find($operation->connectorId);

        return $this->renderer->render($connector, $operation, $values, $this->secretFor($connector));
    }

    /**
     * Really sends the operation, but only if it is a GET: a test must not
     * create, change or delete anything on the other side.
     *
     * @param array<string, mixed> $values
     * @return array{request: OutboundRequest, response: OutboundResponse}
     * @throws \LogicException
     * @throws InvalidConnectorException
     */
    public function sendOperationTest(string $operationId, array $values): array
    {
        $operation = $this->findOperation($operationId);
        if ($operation->method !== 'GET') {
            throw InvalidConnectorException::of('Solo se pueden enviar de prueba las operaciones GET: una prueba no debe crear ni cambiar nada en el otro sistema. Usa la vista previa para revisar las demás.');
        }

        $request = $this->previewOperation($operationId, $values);

        return ['request' => $request, 'response' => $this->caller->send($request)];
    }

    // ------------------------------------------------------------------ internals

    /** @throws InvalidConnectorException when the saved secret cannot be read */
    private function secretFor(Connector $connector): ?string
    {
        if (!$connector->authType->needsSecret()) {
            return null;
        }
        $stored = $this->connectors->findEncryptedSecret($connector->id);
        if ($stored === null) {
            return null;
        }

        return $this->cipher->decrypt($stored)
            ?? throw InvalidConnectorException::of('No se pudo leer la credencial guardada (cambió el secreto de la instancia): escríbela de nuevo.');
    }

    /** @return list<string> */
    private function secretProblems(string $secret, bool $mustWrite): array
    {
        if ($secret === '') {
            return $mustWrite ? ['Escribe la credencial del conector (token, clave o contraseña).'] : [];
        }
        if (mb_strlen($secret) > self::MAX_SECRET_LENGTH) {
            return [sprintf('La credencial es demasiado larga (máximo %d caracteres).', self::MAX_SECRET_LENGTH)];
        }
        if (preg_match('/[\r\n]/', $secret) === 1) {
            return ['La credencial no puede tener saltos de línea.'];
        }

        return [];
    }

    /**
     * @param list<string> $problems filled with what is wrong
     */
    private function build(
        string $id,
        string $name,
        string $label,
        string $baseUrl,
        string $network,
        string $authType,
        ?string $authHeaderName,
        ?string $authUsername,
        ?string $testPath,
        ?string $staticHeadersText,
        int $timeoutSeconds,
        int $maxAttempts,
        bool $isActive,
        bool $hasSecret,
        array &$problems,
    ): ?Connector {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            $problems[] = sprintf('La etiqueta es obligatoria (máximo %d caracteres).', self::MAX_LABEL_LENGTH);
        }

        $net = ConnectorNetwork::tryFrom($network);
        if ($net === null) {
            $problems[] = 'La red del conector debe ser "pública" o "privada".';
        }

        $auth = ConnectorAuthType::tryFrom($authType);
        if ($auth === null) {
            $problems[] = 'El tipo de autenticación no es válido.';
        }

        $baseUrl = trim($baseUrl);
        if ($net !== null) {
            foreach ($this->baseUrlProblems($baseUrl, $net) as $p) {
                $problems[] = $p;
            }
        }

        $authHeaderName = $authHeaderName === null ? null : trim($authHeaderName);
        $authUsername = $authUsername === null ? null : trim($authUsername);
        if ($auth === ConnectorAuthType::ApiKey) {
            if ($authHeaderName === null || preg_match(self::RE_HEADER_NAME, $authHeaderName) !== 1) {
                $problems[] = 'Indica el nombre de la cabecera de la clave (por ejemplo "X-API-Key").';
            } elseif (in_array(strtolower($authHeaderName), self::RESERVED_HEADERS, true)) {
                $problems[] = sprintf('La cabecera "%s" está reservada: usa otro nombre.', $authHeaderName);
            }
        }
        if ($auth === ConnectorAuthType::Basic && ($authUsername === null || $authUsername === '' || mb_strlen($authUsername) > 190 || str_contains($authUsername, ':'))) {
            $problems[] = 'Indica el usuario de la autenticación básica (sin ":").';
        }

        $testPath = $testPath === null ? null : trim($testPath);
        if ($testPath !== null && $testPath !== '') {
            if (!str_starts_with($testPath, '/') || strlen($testPath) > 300 || preg_match('/[\s#]|:\/\/|(^|\/)\.\.(\/|$)/', $testPath) === 1) {
                $problems[] = 'La ruta de prueba debe empezar con "/" y no puede llevar espacios, "#", "..", ni una dirección completa.';
            }
        } else {
            $testPath = null;
        }

        $headers = $this->parseStaticHeaders((string) $staticHeadersText, $problems);

        if ($timeoutSeconds < 1 || $timeoutSeconds > self::MAX_TIMEOUT_SECONDS) {
            $problems[] = sprintf('El tiempo máximo por llamada va de 1 a %d segundos.', self::MAX_TIMEOUT_SECONDS);
        }
        if ($maxAttempts < 1 || $maxAttempts > self::MAX_ATTEMPTS) {
            $problems[] = sprintf('Los intentos van de 1 a %d.', self::MAX_ATTEMPTS);
        }

        if ($net === null || $auth === null) {
            return null;
        }

        return new Connector(
            $id,
            $name,
            $label,
            rtrim($baseUrl, '/'),
            $net,
            $auth,
            $auth === ConnectorAuthType::ApiKey ? $authHeaderName : null,
            $auth === ConnectorAuthType::Basic ? $authUsername : null,
            $auth->needsSecret() && $hasSecret,
            $testPath,
            $headers,
            $timeoutSeconds,
            $maxAttempts,
            $isActive,
        );
    }

    /** @return list<string> */
    private function baseUrlProblems(string $baseUrl, ConnectorNetwork $network): array
    {
        if ($baseUrl === '' || strlen($baseUrl) > self::MAX_URL_LENGTH || preg_match('/\s/', $baseUrl) === 1) {
            return [sprintf('La dirección del sistema es obligatoria, sin espacios (máximo %d caracteres).', self::MAX_URL_LENGTH)];
        }

        $parts = parse_url($baseUrl);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return ['La dirección debe ser una URL completa, por ejemplo https://api.ejemplo.cl/v1.'];
        }

        $problems = [];
        if (!in_array(strtolower($parts['scheme']), $network->allowedSchemes(), true)) {
            $problems[] = $network === ConnectorNetwork::Public
                ? 'Un conector de red pública solo acepta direcciones https.'
                : 'La dirección debe empezar con http:// o https://.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            $problems[] = 'La dirección no puede llevar usuario ni contraseña: usa la autenticación del conector.';
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            $problems[] = 'La dirección no puede llevar parámetros ni "#": van en cada operación.';
        }

        return $problems;
    }

    /**
     * @param list<string> $problems
     * @return list<array{name: string, value: string}>
     */
    private function parseStaticHeaders(string $text, array &$problems): array
    {
        $headers = [];
        $seen = [];
        foreach ($this->lines($text) as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                $problems[] = sprintf('Cabecera mal escrita: "%s" (usa "Nombre: valor").', $line);
                continue;
            }
            $name = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            if (preg_match(self::RE_HEADER_NAME, $name) !== 1 || $value === '' || mb_strlen($value) > 500) {
                $problems[] = sprintf('Cabecera mal escrita: "%s".', $line);
                continue;
            }
            if (in_array(strtolower($name), self::RESERVED_HEADERS, true)) {
                $problems[] = sprintf('La cabecera "%s" está reservada: la pone el conector o el sistema.', $name);
                continue;
            }
            if (isset($seen[strtolower($name)])) {
                $problems[] = sprintf('La cabecera "%s" está repetida.', $name);
                continue;
            }
            $seen[strtolower($name)] = true;
            $headers[] = ['name' => $name, 'value' => $value];
        }
        if (count($headers) > self::MAX_STATIC_HEADERS) {
            $problems[] = sprintf('Máximo %d cabeceras fijas.', self::MAX_STATIC_HEADERS);
        }

        return $headers;
    }

    /**
     * @param list<string> $problems
     */
    private function buildOperation(
        string $id,
        string $connectorId,
        string $code,
        string $label,
        string $method,
        string $pathTemplate,
        string $paramsText,
        string $queryText,
        string $bodyText,
        string $successCodesText,
        int $sortOrder,
        string $kind,
        string $pullConfigText,
        array &$problems,
    ): ?ConnectorOperation {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            $problems[] = sprintf('La etiqueta es obligatoria (máximo %d caracteres).', self::MAX_LABEL_LENGTH);
        }

        $method = strtoupper(trim($method));
        if (!in_array($method, ConnectorOperation::METHODS, true)) {
            $problems[] = sprintf('El método debe ser uno de: %s.', implode(', ', ConnectorOperation::METHODS));
        }

        $pathTemplate = trim($pathTemplate);
        if (!str_starts_with($pathTemplate, '/') || strlen($pathTemplate) > 500 || preg_match('/[\s?#]|:\/\/|(^|\/)\.\.(\/|$)/', $pathTemplate) === 1) {
            $problems[] = 'La ruta debe empezar con "/" y no puede llevar espacios, "?", "#", "..", ni una dirección completa (los parámetros de URL van aparte).';
        }

        $params = $this->parseParams($paramsText, $problems);
        $query = $this->parsePairs($queryText, 'name', self::RE_QUERY_NAME, self::MAX_QUERY_LINES, 'de URL', $problems);
        $body = $this->parsePairs($bodyText, 'path', null, self::MAX_BODY_LINES, 'del cuerpo', $problems);
        $this->checkBody($body, $method, $problems);

        $declared = [];
        foreach ($params as $p) {
            $declared[$p->name] = $p;
        }
        foreach (OperationRenderer::markersIn($pathTemplate) as $marker) {
            if (!isset($declared[$marker])) {
                $problems[] = sprintf('La ruta usa {%s}, que no está declarado como parámetro.', $marker);
            } elseif (!$declared[$marker]->required) {
                $problems[] = sprintf('El parámetro {%s} va en la ruta, así que no puede ser opcional.', $marker);
            }
        }
        foreach ([...array_column($query, 'value'), ...array_column($body, 'value')] as $value) {
            foreach (OperationRenderer::markersIn($value) as $marker) {
                if (!isset($declared[$marker])) {
                    $problems[] = sprintf('Se usa {%s}, que no está declarado como parámetro.', $marker);
                }
            }
        }

        $codes = $this->parseSuccessCodes($successCodesText, $problems);

        $pull = null;
        if ($kind === ConnectorOperation::KIND_PULL) {
            if ($method !== 'GET') {
                $problems[] = 'Una operación de lectura programada debe usar el método GET.';
            }
            if ($params !== [] || $body !== [] || OperationRenderer::markersIn($pathTemplate) !== []) {
                $problems[] = 'Una operación de lectura programada no lleva parámetros ni cuerpo: se ejecuta sola, sin que nadie le dé valores.';
            }
            $pull = PullConfig::fromJson($pullConfigText, $problems);
            if ($pull !== null) {
                $this->checkPull($pull, $problems);
            }
        }

        if ($problems !== []) {
            return null;
        }

        return new ConnectorOperation($id, $connectorId, $code, $label, $kind, $method, $pathTemplate, $query, $body, $params, $codes, $sortOrder, $pull);
    }

    /**
     * What only the rest of the system knows: the timetable parses, the entity
     * exists and every field named in the mapping exists in it.
     *
     * @param list<string> $problems
     */
    private function checkPull(PullConfig $pull, array &$problems): void
    {
        if ($this->schedules !== null && !$this->schedules->isValid($pull->schedule)) {
            $problems[] = sprintf('"schedule" no es un horario válido: "%s".', $pull->schedule);
        }

        if ($this->entities === null) {
            return;
        }
        try {
            $meta = $this->entities->get($pull->entity);
        } catch (\Throwable) {
            $problems[] = sprintf('La entidad "%s" no existe.', $pull->entity);

            return;
        }
        foreach ([$pull->externalIdField, ...array_column($pull->mapping, 'field')] as $field) {
            if ($meta->fieldByLogicalName($field) === null) {
                $problems[] = sprintf('La entidad "%s" no tiene el campo "%s".', $pull->entity, $field);
            }
        }
    }

    /**
     * @param list<string> $problems
     * @return list<OperationParam>
     */
    private function parseParams(string $text, array &$problems): array
    {
        $params = [];
        $seen = [];
        foreach ($this->lines($text) as $line) {
            $parts = array_map('trim', explode(',', $line));
            $name = $parts[0];
            $type = $parts[1] ?? 'string';
            $flag = strtolower($parts[2] ?? 'required');
            if (preg_match(self::RE_PARAM, $name) !== 1 || !in_array($type, OperationParam::TYPES, true) || !in_array($flag, ['required', 'optional'], true) || count($parts) > 3) {
                $problems[] = sprintf('Parámetro mal escrito: "%s" (usa "nombre,tipo" o "nombre,tipo,optional"; tipos: %s).', $line, implode(', ', OperationParam::TYPES));
                continue;
            }
            if (isset($seen[$name])) {
                $problems[] = sprintf('El parámetro "%s" está repetido.', $name);
                continue;
            }
            $seen[$name] = true;
            $params[] = new OperationParam($name, $type, $flag === 'required');
        }
        if (count($params) > self::MAX_PARAMS) {
            $problems[] = sprintf('Máximo %d parámetros.', self::MAX_PARAMS);
        }

        return $params;
    }

    /**
     * Lines "key=value" into a list of pairs. $keyField is 'name' or 'path'.
     *
     * @param list<string> $problems
     * @return list<array<string, string>>
     */
    private function parsePairs(string $text, string $keyField, ?string $keyPattern, int $max, string $what, array &$problems): array
    {
        $pairs = [];
        $seen = [];
        foreach ($this->lines($text) as $line) {
            $pos = strpos($line, '=');
            if ($pos === false) {
                $problems[] = sprintf('Línea %s mal escrita: "%s" (usa "nombre=valor").', $what, $line);
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            $keyOk = $keyPattern !== null
                ? preg_match($keyPattern, $key) === 1
                : $key !== '' && array_reduce(explode('.', $key), static fn (bool $ok, string $s): bool => $ok && preg_match(self::RE_BODY_SEGMENT, $s) === 1, true);
            if (!$keyOk || mb_strlen($value) > 500) {
                $problems[] = sprintf('Línea %s mal escrita: "%s".', $what, $line);
                continue;
            }
            if (isset($seen[$key])) {
                $problems[] = sprintf('"%s" está repetido.', $key);
                continue;
            }
            $seen[$key] = true;
            $pairs[] = [$keyField => $key, 'value' => $value];
        }
        if (count($pairs) > $max) {
            $problems[] = sprintf('Máximo %d líneas %s.', $max, $what);
        }

        return $pairs;
    }

    /**
     * @param list<array<string, string>> $body
     * @param list<string> $problems
     */
    private function checkBody(array $body, string $method, array &$problems): void
    {
        if ($body === []) {
            return;
        }
        if (!in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $problems[] = sprintf('Una operación %s no lleva cuerpo.', $method);
        }
        $paths = array_column($body, 'path');
        foreach ($paths as $a) {
            foreach ($paths as $b) {
                if ($a !== $b && str_starts_with($b, $a . '.')) {
                    $problems[] = sprintf('"%s" es a la vez un valor y un grupo (por "%s"): usa nombres distintos.', $a, $b);
                }
            }
        }
    }

    /**
     * @param list<string> $problems
     * @return list<int>
     */
    private function parseSuccessCodes(string $text, array &$problems): array
    {
        $codes = [];
        foreach (preg_split('/[\s,;]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (!ctype_digit($token) || (int) $token < 100 || (int) $token > 599) {
                $problems[] = sprintf('Código de respuesta no válido: "%s" (de 100 a 599).', $token);
                continue;
            }
            $codes[] = (int) $token;
        }
        if (count($codes) > 20) {
            $problems[] = 'Máximo 20 códigos de éxito.';
        }

        return array_values(array_unique($codes));
    }

    /** @return list<string> Non-empty trimmed lines. */
    private function lines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
