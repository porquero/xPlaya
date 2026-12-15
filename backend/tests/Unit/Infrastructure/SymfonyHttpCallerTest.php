<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Xplaya\Core\Access\Connector\ConnectorNetwork;
use Xplaya\Core\Access\Connector\OutboundRequest;
use Xplaya\Core\Infrastructure\Http\SymfonyHttpCaller;

final class SymfonyHttpCallerTest extends TestCase
{
    private function request(string $url, ConnectorNetwork $network): OutboundRequest
    {
        return new OutboundRequest('GET', $url, ['Authorization' => 'Bearer secreto-123'], null, 5, $network, ['Authorization']);
    }

    private function caller(int &$calls): SymfonyHttpCaller
    {
        $client = new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse('{"ok":true}', ['http_code' => 200]);
        });

        return new SymfonyHttpCaller($client);
    }

    /** @return iterable<string, array{string}> */
    public static function internalAddresses(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/x'];
        yield 'private 10' => ['http://10.1.2.3/x'];
        yield 'private 192' => ['http://192.168.1.10/x'];
        yield 'loopback v6' => ['http://[::1]/x'];
    }

    #[DataProvider('internalAddresses')]
    public function test_a_public_connector_cannot_reach_the_internal_network(string $url): void
    {
        $calls = 0;
        $response = $this->caller($calls)->send($this->request($url, ConnectorNetwork::Public));

        self::assertFalse($response->gotAnswer());
        self::assertSame(0, $calls, 'The request must not leave.');
        self::assertStringNotContainsString('secreto-123', (string) $response->error);
    }

    #[DataProvider('internalAddresses')]
    public function test_a_private_connector_can_reach_the_internal_network(string $url): void
    {
        $calls = 0;
        $response = $this->caller($calls)->send($this->request($url, ConnectorNetwork::Private));

        self::assertTrue($response->gotAnswer(), (string) $response->error);
        self::assertSame(200, $response->statusCode);
        self::assertSame(1, $calls);
    }

    public function test_not_even_a_private_connector_can_reach_the_link_local_range(): void
    {
        $calls = 0;
        $response = $this->caller($calls)->send($this->request('http://169.254.169.254/latest/meta-data', ConnectorNetwork::Private));

        self::assertFalse($response->gotAnswer());
        self::assertSame(0, $calls);
    }

    public function test_the_answer_is_returned_with_an_excerpt(): void
    {
        $client = new MockHttpClient(new MockResponse(str_repeat('a', 5000), ['http_code' => 201]));
        $response = (new SymfonyHttpCaller($client))->send($this->request('http://127.0.0.1/x', ConnectorNetwork::Private));

        self::assertSame(201, $response->statusCode);
        self::assertSame(SymfonyHttpCaller::EXCERPT_LENGTH, mb_strlen($response->bodyExcerpt));
    }

    public function test_a_retry_after_header_is_read(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After: 30']]));
        $response = (new SymfonyHttpCaller($client))->send($this->request('http://127.0.0.1/x', ConnectorNetwork::Private));

        self::assertSame(429, $response->statusCode);
        self::assertSame(30, $response->retryAfterSeconds);
    }
}
