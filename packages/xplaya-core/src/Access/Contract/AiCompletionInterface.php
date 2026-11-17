<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Exception\AiUnavailableException;

/**
 * Pide una respuesta de texto a un modelo de lenguaje. Es la única costura
 * entre xPlaya y un proveedor de IA: quien la implementa sabe de claves,
 * URLs y formatos de cada proveedor; quien la usa solo entrega un texto de
 * sistema y una conversación, y recibe el texto de la respuesta.
 */
interface AiCompletionInterface
{
    /**
     * @param array<int, array{role: 'user'|'assistant', content: string}> $messages Conversación en orden; empieza y termina con 'user'.
     *
     * @throws AiUnavailableException Si no hay IA configurada o la llamada falla (con un mensaje apto para mostrar).
     */
    public function complete(string $system, array $messages): string;
}
