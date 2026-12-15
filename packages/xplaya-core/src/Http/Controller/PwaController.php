<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Makes the app installable on a phone: the web manifest and a minimal
 * service worker. Both are public on purpose (the browser fetches them
 * without a session) and carry nothing private.
 *
 * The worker caches nothing: every page and every save goes to the server, so
 * a person never sees stale or someone else's data. When there is no
 * connection it shows a short "no connection" page instead of the browser's
 * error. Saving without a connection is not supported.
 */
#[AsController]
final class PwaController
{
    public function __construct(private readonly UrlGeneratorInterface $router)
    {
    }

    #[Route(path: '/manifest.webmanifest', name: 'xplaya_pwa_manifest', methods: ['GET'])]
    public function manifest(): JsonResponse
    {
        $icon = $this->router->generate('xplaya_branding_asset', ['kind' => 'favicon']);

        $response = new JsonResponse([
            'name' => 'xPlaya',
            'short_name' => 'xPlaya',
            'start_url' => $this->router->generate('xplaya_dashboard'),
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => '#ffffff',
            'theme_color' => '#206bc4',
            'icons' => [['src' => $icon, 'sizes' => 'any', 'purpose' => 'any']],
        ]);
        $response->headers->set('Content-Type', 'application/manifest+json');
        $response->setPublic();
        $response->setMaxAge(3600);

        return $response;
    }

    #[Route(path: '/service-worker.js', name: 'xplaya_pwa_worker', methods: ['GET'])]
    public function worker(): Response
    {
        $js = <<<'JS'
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (event) { event.waitUntil(self.clients.claim()); });
self.addEventListener('fetch', function (event) {
    if (event.request.mode !== 'navigate') { return; }
    event.respondWith(fetch(event.request).catch(function () {
        return new Response(
            '<!DOCTYPE html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            + '<title>Sin conexión</title><body style="font-family:sans-serif;text-align:center;padding:3rem 1rem">'
            + '<h1>Sin conexión</h1><p>No hay conexión con el servidor. Revisa tu red e inténtalo de nuevo.</p>'
            + '<p><button onclick="location.reload()">Reintentar</button></p></body></html>',
            { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } }
        );
    }));
});
JS;

        $response = new Response($js, 200, ['Content-Type' => 'application/javascript; charset=utf-8', 'Service-Worker-Allowed' => '/']);
        $response->headers->set('Cache-Control', 'no-cache');

        return $response;
    }
}
