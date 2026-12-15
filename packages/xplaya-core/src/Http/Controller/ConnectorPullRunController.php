<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Connector\PullRunner;

/** POST /admin/connectors/pulls/{id}/run - reads one scheduled read right now. */
#[AsController]
final class ConnectorPullRunController
{
    public function __construct(
        private readonly PullRunner $runner,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/connectors/pulls/{id}/run', name: 'xplaya_admin_connector_pull_run', methods: ['POST'])]
    #[IsGranted('xplaya.connectorManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_connector_pull_run', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $flashes = $request->getSession()->getFlashBag();
        try {
            $r = $this->runner->runNow($id, new \DateTimeImmutable());
            if ($r->error !== null) {
                $flashes->add('error', 'No se pudo leer: ' . $r->error);
            } else {
                $flashes->add('success', sprintf('Leídos %d: %d creados, %d actualizados, %d sin cambios, %d errores.', $r->read, $r->created, $r->updated, $r->unchanged, $r->errors));
            }
        } catch (\LogicException $e) {
            $flashes->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_connector_pulls'));
    }
}
