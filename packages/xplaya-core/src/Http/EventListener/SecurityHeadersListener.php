<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds the browser-hardening headers to every response of the main request:
 * a content security policy, protection against being framed by another
 * site, and no content-type guessing. The screens embed their own pages in
 * iframes (modals of related records), so framing from the same origin is
 * allowed. A header a controller already set is left alone.
 */
final class SecurityHeadersListener implements EventSubscriberInterface
{
    // Inline scripts and styles are used by the screens and the import map
    // loads empty data: modules, so those sources stay allowed; everything
    // else (objects, other origins, other sites' forms) is closed.
    private const POLICY = "default-src 'self'; script-src 'self' 'unsafe-inline' data: https://ga.jspm.io; "
        . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; "
        . "frame-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $defaults = [
            'Content-Security-Policy' => self::POLICY,
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];
        foreach ($defaults as $name => $value) {
            if (!$headers->has($name)) {
                $headers->set($name, $value);
            }
        }
    }
}
