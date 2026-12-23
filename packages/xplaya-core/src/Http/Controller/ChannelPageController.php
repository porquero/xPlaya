<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\ChannelAdministrator;

/**
 * GET/POST /admin/channels - settings of the Meta channels and the latest
 * events. Administrators only. The secrets are write-only.
 */
#[AsController]
final class ChannelPageController
{
    public function __construct(
        private readonly ChannelAdministrator $channels,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/channels', name: 'xplaya_admin_channels', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        $problems = [];
        $form = null;

        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'xplaya_admin_channels');
            $form = [
                'enabled' => $request->request->getBoolean('enabled'),
                'graphVersion' => (string) $request->request->get('graphVersion', ''),
            ];
            $problems = $this->channels->save(
                $form['enabled'],
                $form['graphVersion'],
                (string) $request->request->get('appSecret', ''),
                (string) $request->request->get('pageToken', ''),
            );
            if ($problems === []) {
                return $this->back($request, 'Configuración de canales guardada.');
            }
        }

        $settings = $this->channels->settings();

        return new Response($this->twig->render('@XplayaCore/admin/channels/index.html.twig', [
            'settings' => $settings,
            'form' => $form ?? ['enabled' => $settings->enabled, 'graphVersion' => $settings->graphVersion],
            'problems' => $problems,
            'webhookUrl' => $this->router->generate('xplaya_webhook_meta', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'events' => $this->channels->recentEvents(),
        ]), $problems !== [] ? 422 : 200);
    }

    #[Route(path: '/admin/channels/verify-token', name: 'xplaya_admin_channel_verify_token', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function regenerateToken(Request $request): Response
    {
        $this->assertCsrf($request, 'xplaya_admin_channel_verify_token');
        $this->channels->regenerateVerifyToken();

        return $this->back($request, 'Token de verificación nuevo. Actualízalo en tu aplicación de Meta.');
    }

    #[Route(path: '/admin/channels/events/{id}/retry', name: 'xplaya_admin_channel_event_retry', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function retry(Request $request, string $id): Response
    {
        $this->assertCsrf($request, 'xplaya_admin_channel_event_retry');
        $queued = $this->channels->retry($id);

        return $this->back(
            $request,
            $queued ? 'El evento volvió a la cola.' : 'Ese evento ya no se puede reintentar.',
            $queued ? 'success' : 'warning',
        );
    }

    private function assertCsrf(Request $request, string $id): void
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken($id, (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }
    }

    private function back(Request $request, string $message, string $type = 'success'): RedirectResponse
    {
        $request->getSession()->getFlashBag()->add($type, $message);

        return new RedirectResponse($this->router->generate('xplaya_admin_channels'));
    }
}
