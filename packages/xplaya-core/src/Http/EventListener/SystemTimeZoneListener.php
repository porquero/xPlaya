<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\EventListener;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Xplaya\Core\Access\Contract\SessionTimeZoneInterface;
use Xplaya\Core\Admin\SystemSettingsAdministrator;

/**
 * Aplica la zona horaria configurada en "/admin/settings" al inicio de cada
 * petición y de cada comando de consola. Si el ajuste no se puede leer (por
 * ejemplo, antes de aplicar la migración que agrega la columna) se deja la
 * zona del servidor: una pantalla sin zona configurada no debe caerse.
 */
final class SystemTimeZoneListener implements EventSubscriberInterface
{
    public function __construct(
        /** @var \Closure(): SystemSettingsAdministrator */
        private readonly \Closure $settings,
        /** @var \Closure(): SessionTimeZoneInterface */
        private readonly \Closure $sessionTimeZone,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 100],
            ConsoleEvents::COMMAND => ['onCommand', 100],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->apply();
        }
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $this->apply();
    }

    private function apply(): void
    {
        try {
            ($this->sessionTimeZone)()->apply(($this->settings)()->getTimeZone());
        } catch (\Throwable) {
            // Se queda con la zona del servidor.
        }
    }
}
