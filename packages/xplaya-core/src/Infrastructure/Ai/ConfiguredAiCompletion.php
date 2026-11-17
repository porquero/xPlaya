<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Ai;

use Xplaya\Core\Access\Contract\AiCompletionInterface;
use Xplaya\Core\Access\Exception\AiUnavailableException;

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
final class ConfiguredAiCompletion implements AiCompletionInterface
{
    public const PROVIDER_CLAUDE = 'claude';
    public const PROVIDER_OPENROUTER = 'openrouter';

    public function __construct(
        private readonly AiCompletionInterface $claude,
        private readonly AiCompletionInterface $openRouter,
        private readonly ?string $provider = null,
    ) {
    }

    public function complete(string $system, array $messages): string
    {
        return $this->resolve()->complete($system, $messages);
    }

    private function resolve(): AiCompletionInterface
    {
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
