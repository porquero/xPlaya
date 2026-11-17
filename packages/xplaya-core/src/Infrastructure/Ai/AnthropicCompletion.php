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
 * Messages API de Anthropic con el cliente HTTP de Symfony. La clave sale de
 * la variable de entorno ANTHROPIC_API_KEY (nunca de la base de datos ni de
 * una pantalla) y el modelo de SETUP_IA_MODEL, con un valor por defecto.
 * Una sola llamada, sin streaming: el plan se espera completo.
 *
 * Los modelos recientes (Sonnet 5.5 en adelante) razonan por defecto y esos
 * tokens cuentan contra max_tokens, así que un plan grande podía cortarse
 * antes de terminar de escribirse. SETUP_IA_EFFORT controla cuánto razona:
 * low, medium (por defecto), high, xhigh, max, u "off" para no enviar el
 * parámetro (modelos que no lo aceptan).
 */
final class AnthropicCompletion implements AiCompletionInterface, AiProviderInfoInterface
{
    public const DEFAULT_MODEL = 'claude-sonnet-5-5';
    public const DEFAULT_EFFORT = 'medium';
    private const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];
    private const API_VERSION = '2023-06-01';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ?string $apiKey = null,
        private readonly ?string $model = null,
        private readonly int $maxTokens = 24000,
        private readonly float $timeoutSeconds = 270.0,
        private readonly string $endpoint = 'https://api.anthropic.com/v1/messages',
        private readonly ?string $effort = null,
    ) {
    }

    public function complete(string $system, array $messages): string
    {
        if ($this->apiKey === null || trim($this->apiKey) === '') {
            throw new AiUnavailableException('La IA no está configurada: falta la variable de entorno ANTHROPIC_API_KEY en el servidor.');
        }

        $effort = $this->resolveEffort();

        $payload = [
            'model' => $this->resolveModel(),
            'max_tokens' => $this->maxTokens,
            'system' => $system,
            'messages' => $messages,
        ];
        if ($effort !== null) {
            $payload['output_config'] = ['effort' => $effort];
        }

        try {
            $response = $this->http->request('POST', $this->endpoint, [
                'headers' => [
                    'x-api-key' => trim($this->apiKey),
                    'anthropic-version' => self::API_VERSION,
                    'content-type' => 'application/json',
                ],
                'json' => $payload,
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

        if ($status >= 400) {
            $detail = is_array($body['error'] ?? null) ? (string) ($body['error']['message'] ?? '') : '';
            throw new AiUnavailableException(sprintf('El proveedor de IA respondió con error %d%s.', $status, $detail !== '' ? ': ' . $detail : ''));
        }

        if (($body['stop_reason'] ?? null) === 'max_tokens') {
            $used = is_array($body['usage'] ?? null) ? (int) ($body['usage']['output_tokens'] ?? 0) : 0;
            throw new AiUnavailableException(sprintf(
                'La respuesta de la IA se cortó por ser demasiado larga%s. Pide un plan más acotado.',
                $used > 0 ? sprintf(' (%d de %d tokens de salida, contando su razonamiento)', $used, $this->maxTokens) : '',
            ));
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

    public function describe(): string
    {
        try {
            $effort = $this->resolveEffort();
        } catch (AiUnavailableException) {
            $effort = trim((string) $this->effort) . ' (no válido)';
        }

        $text = 'Claude · ' . $this->resolveModel() . ($effort !== null ? ' · esfuerzo ' . $effort : '');
        if ($this->apiKey === null || trim($this->apiKey) === '') {
            $text .= ' · falta ANTHROPIC_API_KEY';
        }

        return $text;
    }

    private function resolveModel(): string
    {
        return $this->model !== null && trim($this->model) !== '' ? trim($this->model) : self::DEFAULT_MODEL;
    }

    /** @return string|null el esfuerzo a enviar, o null si está desactivado */
    private function resolveEffort(): ?string
    {
        $value = $this->effort === null ? '' : strtolower(trim($this->effort));
        if ($value === '') {
            return self::DEFAULT_EFFORT;
        }
        if ($value === 'off' || $value === 'none') {
            return null;
        }
        if (!in_array($value, self::EFFORTS, true)) {
            throw new AiUnavailableException(sprintf('SETUP_IA_EFFORT="%s" no es válido. Usa low, medium, high, xhigh, max u off.', $value));
        }

        return $value;
    }
}
