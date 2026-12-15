<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/**
 * Builds the call of an operation from the values a rule gives it: address,
 * query, JSON body and the headers (static ones and the connector's login).
 * Pure: it never touches the network, so the same code serves the preview on
 * screen and the real send.
 */
final class OperationRenderer
{
    private const MARKER = '/\{([a-zA-Z][a-zA-Z0-9]*)\}/';

    /** @return list<string> The parameter names a template text mentions, in order, without repeats. */
    public static function markersIn(string $text): array
    {
        preg_match_all(self::MARKER, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** The parameter a value is made of when it is exactly one marker, else null. */
    public static function wholeMarker(string $value): ?string
    {
        return preg_match('/^\{([a-zA-Z][a-zA-Z0-9]*)\}$/', $value, $m) === 1 ? $m[1] : null;
    }

    /**
     * @param array<string, mixed> $values by parameter name
     * @param ?string $secret the decrypted token, key or password of the connector
     * @throws InvalidConnectorException when the values do not fit the operation
     */
    public function render(Connector $connector, ConnectorOperation $operation, array $values, ?string $secret): OutboundRequest
    {
        $target = $this->renderTarget($operation, $values);

        return $this->assemble($connector, $operation->method, $target['path'], $target['body'], $secret, null);
    }

    /**
     * The part of a call that depends only on the operation and its values:
     * the path with its query string, and the JSON body. This is what the
     * outgoing queue stores; no credential is involved.
     *
     * @param array<string, mixed> $values by parameter name
     * @return array{path: string, body: ?string}
     * @throws InvalidConnectorException when the values do not fit the operation
     */
    public function renderTarget(ConnectorOperation $operation, array $values): array
    {
        $typed = $this->typedValues($operation, $values);

        $path = (string) preg_replace_callback(
            self::MARKER,
            static fn (array $m): string => rawurlencode((string) self::asText($typed[$m[1]] ?? '')),
            $operation->pathTemplate,
        );

        $query = [];
        foreach ($operation->query as $line) {
            $whole = self::wholeMarker($line['value']);
            if ($whole !== null) {
                if (($typed[$whole] ?? null) === null) {
                    continue;
                }
                $query[$line['name']] = self::asText($typed[$whole]);
                continue;
            }
            $query[$line['name']] = $this->interpolate($line['value'], $typed);
        }

        if ($query !== []) {
            $path .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $body = null;
        if ($operation->body !== []) {
            $tree = [];
            foreach ($operation->body as $line) {
                $whole = self::wholeMarker($line['value']);
                if ($whole !== null) {
                    if (($typed[$whole] ?? null) === null) {
                        continue;
                    }
                    $value = $typed[$whole];
                } else {
                    $value = $this->interpolate($line['value'], $typed);
                }
                $this->put($tree, explode('.', $line['path']), $value);
            }
            $body = json_encode($tree === [] ? new \stdClass() : $tree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return ['path' => $path, 'body' => $body];
    }

    /**
     * Puts a stored target together with the connector's address, headers and
     * login. The login is added here, at the moment of sending, so it never
     * has to be stored with the call.
     *
     * @throws InvalidConnectorException when the connector needs a credential and has none
     */
    public function assemble(Connector $connector, string $method, string $path, ?string $body, ?string $secret, ?string $idempotencyKey): OutboundRequest
    {
        $headers = ['Accept' => 'application/json'];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        foreach ($connector->staticHeaders as $header) {
            $headers[$header['name']] = $header['value'];
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $secretHeaders = [];
        foreach ($this->authHeaders($connector, $secret) as $name => $value) {
            $headers[$name] = $value;
            $secretHeaders[] = $name;
        }

        return new OutboundRequest($method, rtrim($connector->baseUrl, '/') . $path, $headers, $body, $connector->timeoutSeconds, $connector->network, $secretHeaders);
    }

    /**
     * A plain call to a path of the connector, with its headers and login but
     * no operation: what "test the connection" sends.
     */
    public function plainGet(Connector $connector, string $path, ?string $secret): OutboundRequest
    {
        $headers = ['Accept' => 'application/json'];
        foreach ($connector->staticHeaders as $header) {
            $headers[$header['name']] = $header['value'];
        }
        $secretHeaders = [];
        foreach ($this->authHeaders($connector, $secret) as $name => $value) {
            $headers[$name] = $value;
            $secretHeaders[] = $name;
        }

        return new OutboundRequest('GET', rtrim($connector->baseUrl, '/') . $path, $headers, null, $connector->timeoutSeconds, $connector->network, $secretHeaders);
    }

    /** @return array<string, string> */
    private function authHeaders(Connector $connector, ?string $secret): array
    {
        if (!$connector->authType->needsSecret()) {
            return [];
        }
        if ($secret === null || $secret === '') {
            throw InvalidConnectorException::of('El conector no tiene guardada su credencial: escríbela de nuevo en la pantalla del conector.');
        }

        return match ($connector->authType) {
            ConnectorAuthType::Bearer => ['Authorization' => 'Bearer ' . $secret],
            ConnectorAuthType::ApiKey => [($connector->authHeaderName ?? 'X-API-Key') => $secret],
            ConnectorAuthType::Basic => ['Authorization' => 'Basic ' . base64_encode(($connector->authUsername ?? '') . ':' . $secret)],
            ConnectorAuthType::None => [],
        };
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, string|int|float|bool|null>
     */
    private function typedValues(ConnectorOperation $operation, array $values): array
    {
        $problems = [];
        $typed = [];

        foreach (array_keys($values) as $given) {
            if ($operation->param((string) $given) === null) {
                $problems[] = sprintf('La operación "%s" no tiene el parámetro "%s".', $operation->code, $given);
            }
        }

        foreach ($operation->params as $param) {
            $value = $values[$param->name] ?? null;
            if ($value === null || $value === '') {
                if ($param->required) {
                    $problems[] = sprintf('Falta el parámetro obligatorio "%s".', $param->name);
                }
                $typed[$param->name] = null;
                continue;
            }

            switch ($param->type) {
                case 'number':
                    if (!is_numeric($value)) {
                        $problems[] = sprintf('El parámetro "%s" debe ser un número.', $param->name);
                        break;
                    }
                    $typed[$param->name] = $value + 0;
                    break;
                case 'boolean':
                    $bool = self::toBool($value);
                    if ($bool === null) {
                        $problems[] = sprintf('El parámetro "%s" debe ser verdadero o falso.', $param->name);
                        break;
                    }
                    $typed[$param->name] = $bool;
                    break;
                default:
                    if (!is_scalar($value)) {
                        $problems[] = sprintf('El parámetro "%s" debe ser un texto.', $param->name);
                        break;
                    }
                    $typed[$param->name] = (string) $value;
            }
        }

        if ($problems !== []) {
            throw new InvalidConnectorException($problems);
        }

        return $typed;
    }

    private static function toBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (in_array($value, [1, '1', 'true', 'TRUE', 'True'], true)) {
            return true;
        }
        if (in_array($value, [0, '0', 'false', 'FALSE', 'False'], true)) {
            return false;
        }

        return null;
    }

    private static function asText(string|int|float|bool|null $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return $value === null ? '' : (string) $value;
    }

    /** @param array<string, string|int|float|bool|null> $typed */
    private function interpolate(string $text, array $typed): string
    {
        return (string) preg_replace_callback(
            self::MARKER,
            static fn (array $m): string => self::asText($typed[$m[1]] ?? null),
            $text,
        );
    }

    /**
     * @param array<string, mixed> $tree
     * @param list<string> $path
     */
    private function put(array &$tree, array $path, mixed $value): void
    {
        $key = array_shift($path);
        if ($path === []) {
            $tree[$key] = $value;

            return;
        }
        if (!isset($tree[$key]) || !is_array($tree[$key])) {
            $tree[$key] = [];
        }
        $this->put($tree[$key], $path, $value);
    }
}
