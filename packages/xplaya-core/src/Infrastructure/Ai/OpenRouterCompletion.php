<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Ai;

use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Xplaya\Core\Access\Contract\AiCompletionInterface;
use Xplaya\Core\Access\Contract\AiProviderInfoInterface;
use Xplaya\Core\Access\Exception\AiUnavailableException;

/**
 * OpenRouter (openrouter.ai): una sola API compatible con la de OpenAI que
 * da acceso a modelos de muchos proveedores. La clave sale de la variable de
 * entorno OPENROUTER_API_KEY y el modelo de OPENROUTER_MODEL (formato
 * "proveedor/modelo", p. ej. "anthropic/claude-sonnet-4.6"). Misma regla que
 * AnthropicCompletion: nunca de la base de datos ni de una pantalla.
 *
 * Se elige con AI_PROVIDER=openrouter (ver ConfiguredAiCompletion).
 */
final class OpenRouterCompletion implements AiCompletionInterface, AiProviderInfoInterface
{
    public const DEFAULT_MODEL = 'anthropic/claude-sonnet-4.6';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ?string $apiKey = null,
        private readonly ?string $model = null,
        private readonly int $maxTokens = 16000,
        private readonly float $timeoutSeconds = 270.0,
        private readonly string $endpoint = 'https://openrouter.ai/api/v1/chat/completions',
    ) {
    }

    public function complete(string $system, array $messages): string
    {
        if ($this->apiKey === null || trim($this->apiKey) === '') {
            throw new AiUnavailableException('La IA no está configurada: falta la variable de entorno OPENROUTER_API_KEY en el servidor.');
        }

        // OpenAI-compatible: el prompt de sistema viaja como primer mensaje.
        $payload = [['role' => 'system', 'content' => $system]];
        foreach ($messages as $message) {
            $payload[] = $message;
        }

        try {
            $response = $this->http->request('POST', $this->endpoint, [
                'headers' => [
                    'Authorization' => 'Bearer ' . trim($this->apiKey),
                    'Content-Type' => 'application/json',
                    'X-Title' => 'xPlaya',
                ],
                'json' => [
                    'model' => $this->resolveModel(),
                    'max_tokens' => $this->maxTokens,
                    'messages' => $payload,
                ],
                'timeout' => $this->timeoutSeconds,
                'max_duration' => $this->timeoutSeconds,
            ]);

            $status = $response->getStatusCode();
            $body = $response->toArray(false);
        } catch (TransportExceptionInterface $e) {
            // Tanto el tiempo máximo total (max_duration) como el de inactividad
            // son demoras del proveedor, no fallas de conexión: se dicen distinto.
            if ($e instanceof TimeoutExceptionInterface || str_contains($e->getMessage(), 'Max duration')) {
                throw new AiUnavailableException(sprintf(
                    'El proveedor de IA tardó más de %d segundos en responder. Pide un plan más acotado o prueba con un modelo más rápido (los gratuitos suelen ser lentos).',
                    (int) $this->timeoutSeconds,
                ), 0, $e);
            }

            throw new AiUnavailableException('No se pudo contactar al proveedor de IA: ' . $e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            throw new AiUnavailableException('La respuesta del proveedor de IA no se pudo leer: ' . $e->getMessage(), 0, $e);
        }

        // OpenRouter puede devolver el error con estado 4xx/5xx, o incluso
        // dentro de un 200 (error de nivel superior o dentro del choice).
        $choice = is_array($body['choices'][0] ?? null) ? $body['choices'][0] : [];
        $error = is_array($body['error'] ?? null) ? $body['error'] : (is_array($choice['error'] ?? null) ? $choice['error'] : null);
        if ($status >= 400 || $error !== null) {
            $detail = $error !== null ? trim((string) ($error['message'] ?? '')) : '';
            throw new AiUnavailableException(sprintf(
                'El proveedor de IA respondió con error %d%s.',
                $status >= 400 ? $status : (int) ($error['code'] ?? $status),
                $detail !== '' ? ': ' . $detail : '',
            ));
        }

        if (($choice['finish_reason'] ?? null) === 'length') {
            throw new AiUnavailableException('La respuesta de la IA se cortó por ser demasiado larga. Pide un plan más acotado.');
        }

        $content = $choice['message']['content'] ?? null;
        $text = is_string($content) ? $content : '';

        if (trim($text) === '') {
            throw new AiUnavailableException('La IA devolvió una respuesta vacía.');
        }

        return $text;
    }

    public function describe(): string
    {
        $text = 'OpenRouter · ' . $this->resolveModel();
        if ($this->apiKey === null || trim($this->apiKey) === '') {
            $text .= ' · falta OPENROUTER_API_KEY';
        }

        return $text;
    }

    private function resolveModel(): string
    {
        return $this->model !== null && trim($this->model) !== '' ? trim($this->model) : self::DEFAULT_MODEL;
    }
}
