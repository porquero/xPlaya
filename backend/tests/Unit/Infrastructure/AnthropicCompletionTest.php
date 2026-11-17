<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Xplaya\Core\Access\Exception\AiUnavailableException;
use Xplaya\Core\Infrastructure\Ai\AnthropicCompletion;

/** El cliente de Anthropic contra respuestas simuladas: ni red ni clave real. */
final class AnthropicCompletionTest extends TestCase
{
    /** @param array<string, mixed> $body */
    private function client(array $body, int $status = 200, ?string $key = 'sk-test', ?string $model = null, ?string $effort = null, array &$seen = []): AnthropicCompletion
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($body, $status, &$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type: application/json']]);
        });

        return new AnthropicCompletion($http, $key, $model, effort: $effort);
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

    public function test_it_asks_for_medium_effort_by_default(): void
    {
        $seen = [];
        $client = $this->client(['content' => [['type' => 'text', 'text' => 'ok']]], seen: $seen);

        $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);

        self::assertSame(['effort' => 'medium'], json_decode($seen['options']['body'], true)['output_config']);
    }

    public function test_the_effort_can_be_changed_or_turned_off(): void
    {
        $seen = [];
        $this->client(['content' => [['type' => 'text', 'text' => 'ok']]], effort: ' HIGH ', seen: $seen)
            ->complete('sys', [['role' => 'user', 'content' => 'hola']]);
        self::assertSame(['effort' => 'high'], json_decode($seen['options']['body'], true)['output_config']);

        $seen = [];
        $this->client(['content' => [['type' => 'text', 'text' => 'ok']]], effort: 'off', seen: $seen)
            ->complete('sys', [['role' => 'user', 'content' => 'hola']]);
        self::assertArrayNotHasKey('output_config', json_decode($seen['options']['body'], true));
    }

    public function test_an_unknown_effort_is_reported_before_calling_the_provider(): void
    {
        $seen = [];
        $client = $this->client(['content' => [['type' => 'text', 'text' => 'ok']]], effort: 'mucho', seen: $seen);

        try {
            $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
            self::fail('debía rechazar un esfuerzo desconocido');
        } catch (AiUnavailableException $e) {
            self::assertStringContainsString('SETUP_IA_EFFORT', $e->getMessage());
            self::assertSame([], $seen, 'no debe llamar al proveedor');
        }
    }

    public function test_thinking_blocks_are_ignored_and_the_text_is_returned(): void
    {
        $client = $this->client(['stop_reason' => 'end_turn', 'content' => [
            ['type' => 'thinking', 'thinking' => ''],
            ['type' => 'text', 'text' => '{"ok":true}'],
        ]]);

        self::assertSame('{"ok":true}', $client->complete('sys', [['role' => 'user', 'content' => 'hola']]));
    }

    public function test_a_truncated_reply_reports_the_tokens_used(): void
    {
        $client = $this->client([
            'stop_reason' => 'max_tokens',
            'usage' => ['output_tokens' => 24000],
            'content' => [['type' => 'text', 'text' => '{"a"']],
        ]);

        try {
            $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
            self::fail('debía fallar por corte');
        } catch (AiUnavailableException $e) {
            self::assertStringContainsString('se cortó', $e->getMessage());
            self::assertStringContainsString('24000 de 24000 tokens', $e->getMessage());
        }
    }

    public function test_a_slow_provider_is_reported_as_a_delay_not_a_connection_failure(): void
    {
        $http = new MockHttpClient(static function (): never {
            throw new TransportException('Max duration was reached for "https://example.test/".');
        });
        $client = new AnthropicCompletion($http, 'sk-test', null);

        try {
            $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
            self::fail('debía fallar por demora');
        } catch (AiUnavailableException $e) {
            self::assertStringContainsString('tardó más de 270 segundos', $e->getMessage());
            self::assertStringNotContainsString('No se pudo contactar', $e->getMessage());
        }
    }

    public function test_a_real_connection_failure_keeps_its_own_message(): void
    {
        $http = new MockHttpClient(static function (): never {
            throw new TransportException('Could not resolve host');
        });
        $client = new AnthropicCompletion($http, 'sk-test', null);

        $this->expectException(AiUnavailableException::class);
        $this->expectExceptionMessage('No se pudo contactar');
        $client->complete('sys', [['role' => 'user', 'content' => 'hola']]);
    }

    public function test_it_describes_the_provider_model_and_effort(): void
    {
        $http = new MockHttpClient();

        self::assertSame('Claude · claude-sonnet-5-5 · esfuerzo medium', (new AnthropicCompletion($http, 'sk-test'))->describe());
        self::assertSame('Claude · otro-modelo · esfuerzo high', (new AnthropicCompletion($http, 'sk-test', 'otro-modelo', effort: 'high'))->describe());
        self::assertSame('Claude · claude-sonnet-5-5', (new AnthropicCompletion($http, 'sk-test', effort: 'off'))->describe());
    }

    public function test_the_description_warns_when_the_key_is_missing_and_never_shows_it(): void
    {
        $http = new MockHttpClient();

        self::assertStringContainsString('falta ANTHROPIC_API_KEY', (new AnthropicCompletion($http, null))->describe());
        self::assertStringNotContainsString('sk-secreta', (new AnthropicCompletion($http, 'sk-secreta'))->describe());
        self::assertStringContainsString('(no válido)', (new AnthropicCompletion($http, 'sk-test', effort: 'mucho'))->describe());
    }
}
