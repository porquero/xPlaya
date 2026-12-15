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
use Xplaya\Core\Access\Connector\InvalidConnectorException;
use Xplaya\Core\Admin\ConnectorAdministrator;

/**
 * POST /admin/connectors/{id}/test - calls the connector's test path with GET
 * and says what came back. It changes nothing on the other side.
 */
#[AsController]
final class ConnectorTestController
{
    public function __construct(
        private readonly ConnectorAdministrator $connectors,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/connectors/{id}/test', name: 'xplaya_admin_connector_test', methods: ['POST'])]
    #[IsGranted('xplaya.connectorManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_connector_test', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $flashes = $request->getSession()->getFlashBag();
        try {
            $response = $this->connectors->testConnection($id);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        } catch (InvalidConnectorException $e) {
            $flashes->add('error', $e->getMessage());

            return new RedirectResponse($this->router->generate('xplaya_admin_connector_edit', ['id' => $id]));
        }

        if ($response->gotAnswer()) {
            $flashes->add($response->statusCode < 400 ? 'success' : 'warning', sprintf(
                'El sistema respondió %d en %d ms.%s',
                $response->statusCode,
                $response->durationMs,
                $response->statusCode >= 400 ? ' Revisa la ruta de prueba y la credencial.' : '',
            ));
        } else {
            $flashes->add('error', sprintf('No hubo respuesta: %s', $response->error ?? 'error desconocido'));
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_connector_edit', ['id' => $id]));
    }
}
