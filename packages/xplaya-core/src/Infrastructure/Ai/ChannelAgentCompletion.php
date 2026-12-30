<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Ai;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Xplaya\Core\Access\Channel\ChannelEventFailedException;
use Xplaya\Core\Access\Trial\TrialMode;
use Xplaya\Core\Access\Contract\AgentCompletionInterface;
use Xplaya\Core\Access\Contract\AiConfigurationInterface;

/**
 * The channel agent's call: same provider and key as the rest of the system,
 * with its own model and effort. Errors carry only a status code, never the
 * provider's text, which could quote the conversation.
 */
final class ChannelAgentCompletion implements AgentCompletionInterface
{
    private const MAX_TOKENS = 4000;
    private const TIMEOUT = 40;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly AiConfigurationInterface $saved,
        private readonly ?string $provider = null,
        private readonly ?string $anthropicKey = null,
        private readonly ?string $openRouterKey = null,
        private readonly ?TrialMode $trial = null,
    ) {
    }

    public function complete(string $system, array $messages, array $schema, string $model, string $effort): string
    {
        $key = trim((string) $this->saved->apiKey());
        $provider = $key !== '' ? $this->saved->provider() : $this->provider;
        $openRouter = strtolower(trim((string) $provider)) === ConfiguredAiCompletion::PROVIDER_OPENROUTER;
        if ($key === '') {
            $key = trim((string) ($openRouter ? $this->openRouterKey : $this->anthropicKey));
        }
        if ($key === '') {
            throw new ChannelEventFailedException('La IA no está configurada: falta su clave en Configuración general.', true);
        }

        if ($this->trial !== null && !$this->trial->allowsAiRequest()) {
            throw new ChannelEventFailedException('Llegaste al límite diario de consultas a la IA de la prueba gratuita.', true);
        }

        if ($openRouter) {
            $body = $this->post('https://openrouter.ai/api/v1/chat/completions', ['Authorization' => 'Bearer ' . $key], [
                'model' => $model,
                'max_tokens' => self::MAX_TOKENS,
                'messages' => [['role' => 'system', 'content' => $system], ...$messages],
            ]);
            $choice = $body['choices'][0] ?? [];
            if (($choice['finish_reason'] ?? null) !== 'stop') {
                throw new ChannelEventFailedException('La IA no terminó su respuesta.');
            }

            return (string) ($choice['message']['content'] ?? '');
        }

        $output = ['format' => ['type' => 'json_schema', 'schema' => $schema]];
        if ($effort !== 'off') {
            $output['effort'] = $effort;
        }
        $body = $this->post('https://api.anthropic.com/v1/messages', ['x-api-key' => $key, 'anthropic-version' => '2023-06-01'], [
            'model' => $model,
            'max_tokens' => self::MAX_TOKENS,
            'system' => $system,
            'messages' => $messages,
            'output_config' => $output,
        ]);
        // Anything but a finished answer (cut off, refused, off the schema) is not usable.
        if (($body['stop_reason'] ?? null) !== 'end_turn') {
            return '';
        }
        $text = '';
        foreach (is_array($body['content'] ?? null) ? $body['content'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }

        return $text;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $payload
     * @return array<mixed>
     */
    private function post(string $url, array $headers, array $payload): array
    {
        try {
            $response = $this->http->request('POST', $url, [
                'headers' => $headers,
                'json' => $payload,
                'timeout' => self::TIMEOUT,
                'max_duration' => self::TIMEOUT,
            ]);
            $status = $response->getStatusCode();
            if ($status >= 400) {
                throw new ChannelEventFailedException(
                    sprintf('El proveedor de IA respondió con error %d. Revisa la clave y el modelo del agente.', $status),
                    $status < 500 && $status !== 429,
                );
            }

            return $response->toArray(false);
        } catch (ExceptionInterface) {
            throw new ChannelEventFailedException('No hubo respuesta del proveedor de IA.');
        }
    }
}
