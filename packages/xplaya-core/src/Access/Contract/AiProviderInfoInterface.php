<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Dice con qué proveedor y modelo de IA se está trabajando, en una frase
 * lista para mostrar en pantalla (por ejemplo "Claude · claude-sonnet-5-5").
 * Nunca incluye claves; si falta la configuración, lo avisa en la misma frase.
 */
interface AiProviderInfoInterface
{
    public function describe(): string;
}
