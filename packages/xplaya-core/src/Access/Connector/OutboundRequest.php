<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/** A call already built, ready to send. */
final class OutboundRequest
{
    /**
     * @param array<string, string> $headers
     * @param list<string> $secretHeaders Names (any case) of the headers whose value must never be shown.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers,
        public readonly ?string $body,
        public readonly int $timeoutSeconds,
        public readonly ConnectorNetwork $network,
        public readonly array $secretHeaders = [],
    ) {
    }

    /** @return array<string, string> The headers with the secret ones hidden, for showing on screen or writing to a log. */
    public function maskedHeaders(): array
    {
        $secret = array_map('strtolower', $this->secretHeaders);
        $masked = [];
        foreach ($this->headers as $name => $value) {
            $masked[$name] = in_array(strtolower($name), $secret, true) ? '••••••••' : $value;
        }

        return $masked;
    }
}
