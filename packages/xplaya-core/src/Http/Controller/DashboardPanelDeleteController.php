<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\DashboardAdministrator;

/** POST /admin/dashboards/panels/{panelId}/delete - removes a panel from its dashboard. */
#[AsController]
final class DashboardPanelDeleteController
{
    public function __construct(
        private readonly DashboardAdministrator $dashboards,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/dashboards/panels/{panelId}/delete', name: 'xplaya_admin_dashboard_panel_delete', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $panelId, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_dashboard_panel_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $dashboardId = $this->dashboards->findPanel($panelId)->dashboardId;
            $this->dashboards->deletePanel($panelId);
            $request->getSession()->getFlashBag()->add('success', 'Panel quitado.');
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_dashboard_edit', ['id' => $dashboardId]));
    }
}
