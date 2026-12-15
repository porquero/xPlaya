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
use Twig\Environment;
use Xplaya\Core\Access\Connector\ConnectorOperation;
use Xplaya\Core\Access\Connector\InvalidConnectorException;
use Xplaya\Core\Admin\ConnectorAdministrator;

/**
 * GET/POST /admin/connectors/{connectorId}/operations/new and
 * /admin/connectors/operations/{id}/edit - one screen for both. An operation
 * is the only thing a rule can ask a connector to do: the method and the path
 * are fixed here, a rule only gives the values of the parameters.
 */
#[AsController]
final class ConnectorOperationFormPageController
{
    public function __construct(
        private readonly ConnectorAdministrator $connectors,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/connectors/{connectorId}/operations/new', name: 'xplaya_admin_connector_operation_new', methods: ['GET', 'POST'], defaults: ['id' => null])]
    #[Route(path: '/admin/connectors/operations/{id}/edit', name: 'xplaya_admin_connector_operation_edit', methods: ['GET', 'POST'], defaults: ['connectorId' => null])]
    #[IsGranted('xplaya.connectorManage')]
    public function __invoke(Request $request, ?string $connectorId, ?string $id): Response
    {
        try {
            $existing = $id !== null ? $this->connectors->findOperation($id) : null;
            $connector = $this->connectors->find($existing->connectorId ?? (string) $connectorId);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        $form = $this->formFrom($existing);
        $issues = [];

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_connector_operation_form', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }
            $form = [
                'code' => (string) $request->request->get('code', $existing->code ?? ''),
                'label' => (string) $request->request->get('label', ''),
                'method' => (string) $request->request->get('method', 'POST'),
                'pathTemplate' => (string) $request->request->get('pathTemplate', ''),
                'params' => (string) $request->request->get('params', ''),
                'query' => (string) $request->request->get('query', ''),
                'body' => (string) $request->request->get('body', ''),
                'successCodes' => (string) $request->request->get('successCodes', ''),
                'kind' => $existing !== null ? $existing->kind : (string) $request->request->get('kind', ConnectorOperation::KIND_CALL),
                'pullConfig' => (string) $request->request->get('pullConfig', ''),
            ];

            try {
                $rest = [$form['label'], $form['method'], $form['pathTemplate'], $form['params'], $form['query'], $form['body'], $form['successCodes']];
                if ($existing === null) {
                    $kind = $form['kind'] === ConnectorOperation::KIND_PULL ? ConnectorOperation::KIND_PULL : ConnectorOperation::KIND_CALL;
                    $newId = $this->connectors->createOperation($connector->id, $form['code'], ...[...$rest, $kind, $form['pullConfig']]);
                    $request->getSession()->getFlashBag()->add('success', 'Operación creada.');

                    return new RedirectResponse($this->router->generate('xplaya_admin_connector_operation_edit', ['id' => $newId]));
                }
                $this->connectors->updateOperation($existing->id, ...[...$rest, $form['pullConfig']]);
                $request->getSession()->getFlashBag()->add('success', 'Operación guardada.');

                return new RedirectResponse($this->router->generate('xplaya_admin_connector_operation_edit', ['id' => $existing->id]));
            } catch (InvalidConnectorException $e) {
                $issues = $e->problems;
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/connectors/operation_form.html.twig', [
            'connector' => $connector,
            'existing' => $existing,
            'form' => $form,
            'issues' => $issues,
            'methods' => ConnectorOperation::METHODS,
            'test' => null,
        ]), $issues !== [] ? 422 : 200);
    }

    /** @return array<string, string> */
    private function formFrom(?ConnectorOperation $o): array
    {
        return [
            'code' => $o->code ?? '',
            'label' => $o->label ?? '',
            'method' => $o->method ?? 'POST',
            'pathTemplate' => $o->pathTemplate ?? '',
            'params' => $o !== null ? $o->paramsText() : '',
            'query' => $o !== null ? $o->queryText() : '',
            'body' => $o !== null ? $o->bodyText() : '',
            'successCodes' => $o !== null ? $o->successCodesText() : '',
            'kind' => $o->kind ?? ConnectorOperation::KIND_CALL,
            'pullConfig' => $o?->pull?->toJson() ?? '',
        ];
    }
}
