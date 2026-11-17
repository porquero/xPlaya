<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

use Xplaya\Core\Access\Exception\AiUnavailableException;

/** Convierte la instrucción de una persona en un plan listo para revisar. */
interface PlanGeneratorInterface
{
    /**
     * @throws \InvalidArgumentException Si la instrucción está vacía o es demasiado larga.
     * @throws AiUnavailableException    Si la IA no está configurada o no pudo responder.
     */
    public function generate(string $instruction): PlanGenerationResult;
}
