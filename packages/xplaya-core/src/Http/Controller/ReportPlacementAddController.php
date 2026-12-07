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
use Xplaya\Core\Access\Dashboard\InvalidReportingConfigException;
use Xplaya\Core\Admin\ReportPlacementAdministrator;

/** POST /admin/reports/{id}/placements - shows the report above the detail or the list of an entity. */
#[AsController]
final class ReportPlacementAddController
{
    public function __construct(
        private readonly ReportPlacementAdministrator $placements,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/reports/{id}/placements', name: 'xplaya_admin_report_placement_add', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_report_placement_add', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $flash = $request->getSession()->getFlashBag();
        try {
            // The place and the entity travel together as "destination|Entity".
            [$destination, $entityName] = array_pad(explode('|', (string) $request->request->get('target', ''), 2), 2, '');
            $this->placements->add($id, $destination, $entityName);
            $flash->add('success', 'Informe colocado.');
        } catch (InvalidReportingConfigException $e) {
            $flash->add('error', 'No se colocó el informe: ' . implode(' ', $e->issues));
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_report_edit', ['id' => $id]));
    }
}
