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
use Xplaya\Core\Admin\OutboundCallAdministrator;

/** POST /admin/connectors/calls/{id}/retry - puts a failed or dropped call back in the queue to be sent now. */
#[AsController]
final class ConnectorCallRetryController
{
    public function __construct(
        private readonly OutboundCallAdministrator $calls,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/connectors/calls/{id}/retry', name: 'xplaya_admin_connector_call_retry', methods: ['POST'])]
    #[IsGranted('xplaya.connectorManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_connector_call_retry', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $flashes = $request->getSession()->getFlashBag();
        try {
            $this->calls->retry($id);
            $flashes->add('success', 'La llamada volvió a la cola y se enviará en el próximo minuto.');
        } catch (\LogicException $e) {
            $flashes->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_connector_calls', array_filter([
            'status' => (string) $request->request->get('status', ''),
            'connector' => (string) $request->request->get('connector', ''),
            'page' => (string) $request->request->get('page', ''),
        ])));
    }
}
