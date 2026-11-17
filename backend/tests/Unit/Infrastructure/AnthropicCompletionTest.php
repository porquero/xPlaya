<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Xplaya\Core\Access\Exception\AiUnavailableException;
use Xplaya\Core\Infrastructure\Ai\AnthropicCompletion;

/** El cliente de Anthropic contra respuestas simuladas: ni red ni clave real. */
final class AnthropicCompletionTest extends TestCase
{
    /** @param array<string, mixed> $body */
    private function client(array $body, int $status = 200, ?string $key = 'sk-test', ?string $model = null, array &$seen = []): AnthropicCompletion
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($body, $status, &$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type: application/json']]);
        });

        return new AnthropicCompletion($http, $key, $model);
    }

    public function test_without_an_api_key_it_explains_how_to_configure_it(): void
    {
        $client = $this->client([], key: null);

        try {
            $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
            self::fail('debía fallar sin clave');
        } catch (AiUnavailableException $e) {
            self::assertStringContainsString('ANTHROPIC_API_KEY', $e->getMessage());
        }
    }

    public function test_a_successful_reply_joins_the_text_blocks(): void
    {
        $seen = [];
        $client = $this->client([
            'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => '{"a":'], ['type' => 'text', 'text' => '1}']],
        ], seen: $seen);

        $text = $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);

        self::assertSame('{"a":1}', $text);
        self::assertSame('POST', $seen['method']);
        self::assertSame('https://api.anthropic.com/v1/messages', $seen['url']);

        $sent = json_decode($seen['options']['body'], true);
        self::assertSame(AnthropicCompletion::DEFAULT_MODEL, $sent['model']);
        self::assertSame('sys', $sent['system']);
        self::assertSame([['role' => 'user', 'content' => 'hola']], $sent['messages']);
        self::assertContains('x-api-key: sk-test', $seen['options']['normalized_headers']['x-api-key'] ?? []);
    }

    public function test_the_model_can_be_overridden(): void
    {
        $seen = [];
        $client = $this->client(['content' => [['type' => 'text', 'text' => 'ok']]], model: 'otro-modelo', seen: $seen);

        $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);

        self::assertSame('otro-modelo', json_decode($seen['options']['body'], true)['model']);
    }

    public function test_an_error_status_surfaces_the_provider_message(): void
    {
        $client = $this->client(['error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], status: 401);

        try {
            $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
            self::fail('debía fallar con 401');
        } catch (AiUnavailableException $e) {
            self::assertStringContainsString('401', $e->getMessage());
            self::assertStringContainsString('invalid x-api-key', $e->getMessage());
        }
    }

    public function test_a_truncated_reply_is_reported(): void
    {
        $client = $this->client(['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"a"']]]);

        $this->expectException(AiUnavailableException::class);
        $this->expectExceptionMessage('se cortó');
        $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
    }

    public function test_an_empty_reply_is_reported(): void
    {
        $client = $this->client(['content' => []]);

        $this->expectException(AiUnavailableException::class);
        $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
    }
}
