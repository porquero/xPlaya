<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

use Xplaya\Core\Access\Connector\ConnectorNetwork;
use Xplaya\Core\Access\Connector\OutboundRequest;
use Xplaya\Core\Access\Contract\HttpCallerInterface;

/** Calls to Meta's Graph API. The token travels in a header, never in the address. */
final class GraphClient
{
    private const BASE = 'https://graph.facebook.com/';
    private const TIMEOUT = 15;

    /** Error codes Meta uses for "too many calls", which come as a 400. */
    private const RATE_LIMIT_CODES = [1, 2, 4, 17, 32, 341, 613];

    public function __construct(private readonly HttpCallerInterface $http)
    {
    }

    /**
     * @param array<string, string> $query
     * @return array<mixed>
     * @throws ChannelEventFailedException permanent unless it is worth trying again
     */
    public function get(string $version, string $path, array $query, string $token): array
    {
        return $this->call('GET', $version . '/' . $path . '?' . http_build_query($query), null, $token);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<mixed>
     * @throws ChannelEventFailedException permanent unless it is worth trying again
     */
    public function post(string $version, string $path, array $payload, string $token): array
    {
        return $this->call('POST', $version . '/' . $path, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $token);
    }

    /** @return array<mixed> */
    private function call(string $method, string $address, ?string $body, string $token): array
    {
        $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $response = $this->http->send(new OutboundRequest(
            $method,
            self::BASE . $address,
            $headers,
            $body,
            self::TIMEOUT,
            ConnectorNetwork::Public,
            ['Authorization'],
        ));

        if (!$response->gotAnswer()) {
            throw new ChannelEventFailedException('No hubo respuesta de Meta.');
        }
        $body = json_decode((string) $response->body, true);
        if ($response->statusCode >= 200 && $response->statusCode < 300 && is_array($body)) {
            return $body;
        }

        $code = is_array($body) && is_int($body['error']['code'] ?? null) ? $body['error']['code'] : 0;
        $temporary = $response->statusCode >= 500 || $response->statusCode === 429 || in_array($code, self::RATE_LIMIT_CODES, true);

        throw new ChannelEventFailedException(
            sprintf('Meta respondió %d (código de error %d).', $response->statusCode, $code),
            !$temporary,
        );
    }
}
