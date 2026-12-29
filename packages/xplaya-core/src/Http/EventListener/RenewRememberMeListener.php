<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;
use Xplaya\Core\Security\Human\XplayaUser;

/**
 * Once a day of use, issues the remember-me cookie again so that its expiry
 * keeps moving forward: whoever uses the system is never asked to log in again.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
final class RenewRememberMeListener
{
    private const SESSION_KEY = 'xplaya.remember_renewed_at';

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly ?RememberMeHandlerInterface $rememberMe = null,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $user = $this->tokenStorage->getToken()?->getUser();

        if (!$event->isMainRequest() || $this->rememberMe === null || !$user instanceof XplayaUser || !$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if (time() - (int) $session->get(self::SESSION_KEY, 0) < 86400) {
            return;
        }

        $this->rememberMe->createRememberMeCookie($user);
        $session->set(self::SESSION_KEY, time());
    }
}
