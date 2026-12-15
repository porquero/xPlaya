<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/**
 * One named thing a connector can do: a method and a path on the connector's
 * address, with `{marker}`s that a rule fills in. A rule can only name an
 * operation; it can never choose the host, the method or the path, which is
 * what makes it safe to let a plan write rules that call outside.
 *
 * Query and body values follow one rule: a value that is exactly `{param}`
 * keeps the type of that parameter (a number stays a number); any other text
 * is a string, with every `{param}` inside it replaced.
 */
final class ConnectorOperation
{
    public const KIND_CALL = 'call';

    public const KIND_PULL = 'pull';

    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * @param list<array{name: string, value: string}> $query
     * @param list<array{path: string, value: string}> $body
     * @param list<OperationParam> $params
     * @param list<int> $successCodes Empty means any 2xx.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $connectorId,
        public readonly string $code,
        public readonly string $label,
        public readonly string $kind,
        public readonly string $method,
        public readonly string $pathTemplate,
        public readonly array $query,
        public readonly array $body,
        public readonly array $params,
        public readonly array $successCodes,
        public readonly int $sortOrder = 0,
        public readonly ?PullConfig $pull = null,
    ) {
    }

    public function isPull(): bool
    {
        return $this->kind === self::KIND_PULL;
    }

    public function param(string $name): ?OperationParam
    {
        foreach ($this->params as $param) {
            if ($param->name === $name) {
                return $param;
            }
        }

        return null;
    }

    public function isSuccess(int $status): bool
    {
        return $this->successCodes === [] ? $status >= 200 && $status < 300 : in_array($status, $this->successCodes, true);
    }

    public function paramsText(): string
    {
        return implode("\n", array_map(
            static fn (OperationParam $p): string => $p->name . ',' . $p->type . ($p->required ? '' : ',optional'),
            $this->params,
        ));
    }

    public function queryText(): string
    {
        return implode("\n", array_map(static fn (array $q): string => $q['name'] . '=' . $q['value'], $this->query));
    }

    public function bodyText(): string
    {
        return implode("\n", array_map(static fn (array $b): string => $b['path'] . '=' . $b['value'], $this->body));
    }

    public function successCodesText(): string
    {
        return implode(', ', $this->successCodes);
    }
}
