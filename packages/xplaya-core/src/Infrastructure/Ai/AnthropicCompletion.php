<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Ai;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Xplaya\Core\Access\Contract\AiCompletionInterface;
use Xplaya\Core\Access\Exception\AiUnavailableException;

/**
 * Messages API de Anthropic con el cliente HTTP de Symfony. La clave sale de
 * la variable de entorno ANTHROPIC_API_KEY (nunca de la base de datos ni de
 * una pantalla) y el modelo de SETUP_IA_MODEL, con un valor por defecto.
 * Una sola llamada, sin streaming: el plan se espera completo.
 */
final class AnthropicCompletion implements AiCompletionInterface
{
    public const DEFAULT_MODEL = 'claude-sonnet-5-5';
    private const API_VERSION = '2023-06-01';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ?string $apiKey = null,
        private readonly ?string $model = null,
        private readonly int $maxTokens = 16000,
        private readonly float $timeoutSeconds = 180.0,
        private readonly string $endpoint = 'https://api.anthropic.com/v1/messages',
    ) {
    }

    public function complete(string $system, array $messages): string
    {
        if ($this->apiKey === null || trim($this->apiKey) === '') {
            throw new AiUnavailableException('La IA no está configurada: falta la variable de entorno ANTHROPIC_API_KEY en el servidor.');
        }

        try {
            $response = $this->http->request('POST', $this->endpoint, [
                'headers' => [
                    'x-api-key' => trim($this->apiKey),
                    'anthropic-version' => self::API_VERSION,
                    'content-type' => 'application/json',
                ],
                'json' => [
                    'model' => $this->model !== null && trim($this->model) !== '' ? trim($this->model) : self::DEFAULT_MODEL,
                    'max_tokens' => $this->maxTokens,
                    'system' => $system,
                    'messages' => $messages,
                ],
                'timeout' => $this->timeoutSeconds,
                'max_duration' => $this->timeoutSeconds,
            ]);

            $status = $response->getStatusCode();
            $body = $response->toArray(false);
        } catch (TransportExceptionInterface $e) {
            throw new AiUnavailableException('No se pudo contactar al proveedor de IA: ' . $e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            throw new AiUnavailableException('La respuesta del proveedor de IA no se pudo leer: ' . $e->getMessage(), 0, $e);
        }

        if ($status >= 400) {
            $detail = is_array($body['error'] ?? null) ? (string) ($body['error']['message'] ?? '') : '';
            throw new AiUnavailableException(sprintf('El proveedor de IA respondió con error %d%s.', $status, $detail !== '' ? ': ' . $detail : ''));
        }

        if (($body['stop_reason'] ?? null) === 'max_tokens') {
            throw new AiUnavailableException('La respuesta de la IA se cortó por ser demasiado larga. Pide un plan más acotado.');
        }

        $text = '';
        foreach (is_array($body['content'] ?? null) ? $body['content'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }

        if (trim($text) === '') {
            throw new AiUnavailableException('La IA devolvió una respuesta vacía.');
        }

        return $text;
    }
}
