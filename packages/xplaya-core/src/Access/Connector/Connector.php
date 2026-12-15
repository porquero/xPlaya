<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/**
 * An external system xPlaya can talk to. Holds no secret: the encrypted one
 * lives in the gateway and is only ever read to build a request.
 */
final class Connector
{
    /** @param list<array{name: string, value: string}> $staticHeaders Headers that are not secret and go on every call. */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $label,
        public readonly string $baseUrl,
        public readonly ConnectorNetwork $network,
        public readonly ConnectorAuthType $authType,
        public readonly ?string $authHeaderName,
        public readonly ?string $authUsername,
        public readonly bool $hasSecret,
        public readonly ?string $testPath,
        public readonly array $staticHeaders,
        public readonly int $timeoutSeconds,
        public readonly int $maxAttempts,
        public readonly bool $isActive,
    ) {
    }

    /** The static headers as the screen edits them: one "Name: value" per line. */
    public function staticHeadersText(): string
    {
        return implode("\n", array_map(static fn (array $h): string => $h['name'] . ': ' . $h['value'], $this->staticHeaders));
    }

    public function withMaxAttempts(int $maxAttempts): self
    {
        return new self($this->id, $this->name, $this->label, $this->baseUrl, $this->network, $this->authType, $this->authHeaderName, $this->authUsername, $this->hasSecret, $this->testPath, $this->staticHeaders, $this->timeoutSeconds, $maxAttempts, $this->isActive);
    }

    public function withSecretFlag(bool $hasSecret): self
    {
        return new self(
            $this->id, $this->name, $this->label, $this->baseUrl, $this->network, $this->authType,
            $this->authHeaderName, $this->authUsername, $hasSecret, $this->testPath, $this->staticHeaders,
            $this->timeoutSeconds, $this->maxAttempts, $this->isActive,
        );
    }
}
