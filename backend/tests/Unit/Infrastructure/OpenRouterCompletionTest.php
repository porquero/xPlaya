<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Xplaya\Core\Access\Exception\AiUnavailableException;
use Xplaya\Core\Infrastructure\Ai\OpenRouterCompletion;

/** El cliente de OpenRouter contra respuestas simuladas: ni red ni clave real. */
final class OpenRouterCompletionTest extends TestCase
{
    /** @param array<string, mixed> $body */
    private function client(array $body, int $status = 200, ?string $key = 'sk-or-test', ?string $model = null, array &$seen = []): OpenRouterCompletion
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($body, $status, &$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type: application/json']]);
        });

        return new OpenRouterCompletion($http, $key, $model);
    }

    /** @return array<string, mixed> */
    private function reply(string $content, string $finish = 'stop'): array
    {
        return ['choices' => [['finish_reason' => $finish, 'message' => ['role' => 'assistant', 'content' => $content]]]];
    }

    public function test_without_an_api_key_it_explains_how_to_configure_it(): void
    {
        $client = $this->client([], key: null);

        try {
            $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
            self::fail('debía fallar sin clave');
        } catch (AiUnavailableException $e) {
            self::assertStringContainsString('OPENROUTER_API_KEY', $e->getMessage());
        }
    }

    public function test_a_successful_reply_returns_the_message_content(): void
    {
        $seen = [];
        $client = $this->client($this->reply('{"a":1}'), seen: $seen);

        $text = $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);

        self::assertSame('{"a":1}', $text);
        self::assertSame('POST', $seen['method']);
        self::assertSame('https://openrouter.ai/api/v1/chat/completions', $seen['url']);
        self::assertContains('Authorization: Bearer sk-or-test', $seen['options']['normalized_headers']['authorization'] ?? []);
    }

    public function test_the_system_prompt_travels_as_the_first_message(): void
    {
        $seen = [];
        $client = $this->client($this->reply('ok'), seen: $seen);

        $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);

        $sent = json_decode($seen['options']['body'], true);
        self::assertSame(OpenRouterCompletion::DEFAULT_MODEL, $sent['model']);
        self::assertSame(
            [['role' => 'system', 'content' => 'sys'], ['role' => 'user', 'content' => 'hola']],
            $sent['messages'],
        );
        self::assertArrayNotHasKey('system', $sent);
    }

    public function test_the_model_can_be_overridden(): void
    {
        $seen = [];
        $client = $this->client($this->reply('ok'), model: 'openai/gpt-5.2', seen: $seen);

        $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);

        self::assertSame('openai/gpt-5.2', json_decode($seen['options']['body'], true)['model']);
    }

    public function test_an_error_status_surfaces_the_provider_message(): void
    {
        $client = $this->client(['error' => ['code' => 401, 'message' => 'No auth credentials found']], status: 401);

        try {
            $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
            self::fail('debía fallar con 401');
        } catch (AiUnavailableException $e) {
            self::assertStringContainsString('401', $e->getMessage());
            self::assertStringContainsString('No auth credentials found', $e->getMessage());
        }
    }

    public function test_an_error_inside_a_200_reply_is_reported(): void
    {
        $client = $this->client(['error' => ['code' => 502, 'message' => 'Provider returned error']]);

        try {
            $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
            self::fail('debía fallar con el error del 200');
        } catch (AiUnavailableException $e) {
            self::assertStringContainsString('502', $e->getMessage());
            self::assertStringContainsString('Provider returned error', $e->getMessage());
        }
    }

    public function test_a_truncated_reply_is_reported(): void
    {
        $client = $this->client($this->reply('{"a"', 'length'));

        $this->expectException(AiUnavailableException::class);
        $this->expectExceptionMessage('se cortó');
        $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
    }

    public function test_an_empty_or_null_reply_is_reported(): void
    {
        $client = $this->client(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => null]]]]);

        $this->expectException(AiUnavailableException::class);
        $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
    }
}
