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
use Xplaya\Core\Admin\ConnectorAdministrator;

/** POST /admin/connectors/operations/{id}/delete - soft delete of one operation of a connector. */
#[AsController]
final class ConnectorOperationDeleteController
{
    public function __construct(
        private readonly ConnectorAdministrator $connectors,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/connectors/operations/{id}/delete', name: 'xplaya_admin_connector_operation_delete', methods: ['POST'])]
    #[IsGranted('xplaya.connectorManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_connector_operation_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $connectorId = $this->connectors->findOperation($id)->connectorId;
            $this->connectors->deleteOperation($id);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
        $request->getSession()->getFlashBag()->add('success', 'Operación borrada.');

        return new RedirectResponse($this->router->generate('xplaya_admin_connector_edit', ['id' => $connectorId]));
    }
}
