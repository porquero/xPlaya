<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Ai;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Xplaya\Core\Access\Contract\AiCompletionInterface;
use Xplaya\Core\Access\Contract\AiConfigurationInterface;
use Xplaya\Core\Access\Contract\AiProviderInfoInterface;
use Xplaya\Core\Access\Exception\AiUnavailableException;
use Xplaya\Core\Access\Trial\TrialMode;

/**
 * Elige el proveedor de IA según la variable de entorno AI_PROVIDER:
 *
 *   AI_PROVIDER=claude       API de Anthropic (por defecto si no se define)
 *   AI_PROVIDER=openrouter   OpenRouter (openrouter.ai)
 *
 * Es el servicio que el resto del sistema recibe como AiCompletionInterface.
 * Agregar un proveedor nuevo es sumar una entrada aquí y su implementación.
 * Un valor desconocido falla con un mensaje claro en el momento de usar la IA,
 * sin romper el arranque ni el resto de la pantalla.
 */
final class ConfiguredAiCompletion implements AiCompletionInterface, AiProviderInfoInterface
{
    public const PROVIDER_CLAUDE = 'claude';
    public const PROVIDER_OPENROUTER = 'openrouter';

    public function __construct(
        private readonly AiCompletionInterface $claude,
        private readonly AiCompletionInterface $openRouter,
        private readonly ?string $provider = null,
        private readonly ?AiConfigurationInterface $saved = null,
        private readonly ?HttpClientInterface $http = null,
        private readonly ?string $effort = null,
        private readonly ?TrialMode $trial = null,
    ) {
    }

    public function complete(string $system, array $messages): string
    {
        $completion = $this->resolve();
        if ($this->trial !== null && !$this->trial->allowsAiRequest()) {
            throw new AiUnavailableException('Llegaste al límite diario de consultas a la IA de la prueba gratuita.');
        }

        return $completion->complete($system, $messages);
    }

    public function describe(): string
    {
        try {
            $active = $this->resolve();
        } catch (AiUnavailableException $e) {
            return $e->getMessage();
        }

        return $active instanceof AiProviderInfoInterface ? $active->describe() : 'IA';
    }

    private function resolve(): AiCompletionInterface
    {
        // What an administrator saved in the settings screen wins over the
        // server environment, but only once a key was saved there.
        $key = $this->saved?->apiKey();
        if ($key !== null && $key !== '' && $this->http !== null) {
            $model = $this->saved->model();
            $name = $this->saved->provider() ?? self::PROVIDER_CLAUDE;

            return match ($name) {
                self::PROVIDER_OPENROUTER => new OpenRouterCompletion($this->http, $key, $model),
                default => new AnthropicCompletion($this->http, $key, $model, effort: $this->effort),
            };
        }

        $name = $this->provider === null || trim($this->provider) === ''
            ? self::PROVIDER_CLAUDE
            : strtolower(trim($this->provider));

        return match ($name) {
            self::PROVIDER_CLAUDE, 'anthropic' => $this->claude,
            self::PROVIDER_OPENROUTER => $this->openRouter,
            default => throw new AiUnavailableException(sprintf(
                'AI_PROVIDER="%s" no es válido. Usa "%s" o "%s".',
                $name,
                self::PROVIDER_CLAUDE,
                self::PROVIDER_OPENROUTER,
            )),
        };
    }
}
