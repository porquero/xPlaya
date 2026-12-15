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
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Connector\Connector;
use Xplaya\Core\Access\Connector\ConnectorAuthType;
use Xplaya\Core\Access\Connector\ConnectorNetwork;
use Xplaya\Core\Access\Connector\InvalidConnectorException;
use Xplaya\Core\Admin\ConnectorAdministrator;

/**
 * GET/POST /admin/connectors/new and /admin/connectors/{id}/edit - one screen
 * for both. The credential is write-only: it is never put back in the form,
 * and leaving it blank when editing keeps the saved one. Only a platform
 * administrator is offered the private network.
 */
#[AsController]
final class ConnectorFormPageController
{
    public function __construct(
        private readonly ConnectorAdministrator $connectors,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly AuthorizationCheckerInterface $authChecker,
    ) {
    }

    #[Route(path: '/admin/connectors/new', name: 'xplaya_admin_connector_new', methods: ['GET', 'POST'], defaults: ['id' => null])]
    #[Route(path: '/admin/connectors/{id}/edit', name: 'xplaya_admin_connector_edit', methods: ['GET', 'POST'])]
    #[IsGranted('xplaya.connectorManage')]
    public function __invoke(Request $request, ?string $id): Response
    {
        $existing = null;
        if ($id !== null) {
            try {
                $existing = $this->connectors->find($id);
            } catch (\LogicException $e) {
                throw new NotFoundHttpException($e->getMessage());
            }
        }

        $isPlatformAdmin = $this->authChecker->isGranted('ROLE_ADMIN');
        $form = $this->formFrom($existing);
        $issues = [];

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_connector_form', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }
            $form = [
                'name' => (string) $request->request->get('name', $existing->name ?? ''),
                'label' => (string) $request->request->get('label', ''),
                'baseUrl' => (string) $request->request->get('baseUrl', ''),
                'network' => (string) $request->request->get('network', ConnectorNetwork::Public->value),
                'authType' => (string) $request->request->get('authType', ConnectorAuthType::None->value),
                'authHeaderName' => (string) $request->request->get('authHeaderName', ''),
                'authUsername' => (string) $request->request->get('authUsername', ''),
                'testPath' => (string) $request->request->get('testPath', ''),
                'staticHeaders' => (string) $request->request->get('staticHeaders', ''),
                'timeoutSeconds' => (int) $request->request->get('timeoutSeconds', 15),
                'maxAttempts' => (int) $request->request->get('maxAttempts', 6),
                'isActive' => $request->request->getBoolean('isActive'),
            ];
            $secret = (string) $request->request->get('secret', '');

            try {
                $args = [
                    $form['label'], $form['baseUrl'], $form['network'], $form['authType'],
                    $form['authHeaderName'] !== '' ? $form['authHeaderName'] : null,
                    $form['authUsername'] !== '' ? $form['authUsername'] : null,
                    $secret, $form['testPath'], $form['staticHeaders'], $form['timeoutSeconds'], $form['maxAttempts'], $form['isActive'], $isPlatformAdmin,
                ];
                if ($existing === null) {
                    $newId = $this->connectors->createConnector($form['name'], ...$args);
                    $request->getSession()->getFlashBag()->add('success', 'Conector creado. Ahora declara sus operaciones y prueba la conexión.');

                    return new RedirectResponse($this->router->generate('xplaya_admin_connector_edit', ['id' => $newId]));
                }
                $this->connectors->updateConnector($existing->id, ...$args);
                $request->getSession()->getFlashBag()->add('success', 'Conector guardado.');

                return new RedirectResponse($this->router->generate('xplaya_admin_connector_edit', ['id' => $existing->id]));
            } catch (InvalidConnectorException $e) {
                $issues = $e->problems;
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/connectors/form.html.twig', [
            'existing' => $existing,
            'form' => $form,
            'issues' => $issues,
            'isPlatformAdmin' => $isPlatformAdmin,
            'operations' => $existing !== null ? $this->connectors->operationsFor($existing->id) : [],
        ]), $issues !== [] ? 422 : 200);
    }

    /** @return array<string, mixed> */
    private function formFrom(?Connector $c): array
    {
        return [
            'name' => $c->name ?? '',
            'label' => $c->label ?? '',
            'baseUrl' => $c->baseUrl ?? '',
            'network' => $c !== null ? $c->network->value : ConnectorNetwork::Public->value,
            'authType' => $c !== null ? $c->authType->value : ConnectorAuthType::None->value,
            'authHeaderName' => $c->authHeaderName ?? '',
            'authUsername' => $c->authUsername ?? '',
            'testPath' => $c->testPath ?? '',
            'staticHeaders' => $c !== null ? $c->staticHeadersText() : '',
            'timeoutSeconds' => $c->timeoutSeconds ?? 15,
            'maxAttempts' => $c->maxAttempts ?? 6,
            'isActive' => $c->isActive ?? true,
        ];
    }
}
