<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * La IA no pudo responder: falta configurarla, el proveedor rechazó la
 * llamada o la respuesta vino incompleta. El mensaje está escrito para
 * mostrarse tal cual a quien administra el sistema.
 */
final class AiUnavailableException extends \RuntimeException
{
}
