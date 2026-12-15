<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Connector\ConnectorOperation;
use Xplaya\Core\Access\Connector\InvalidConnectorException;
use Xplaya\Core\Admin\ConnectorAdministrator;

/**
 * POST /admin/connectors/operations/{id}/test - shows what the operation would
 * send for the values typed (preview) or, for a GET only, sends it and shows
 * the answer. The credential is hidden in what is shown.
 */
#[AsController]
final class ConnectorOperationTestController
{
    public function __construct(
        private readonly ConnectorAdministrator $connectors,
        private readonly Environment $twig,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/connectors/operations/{id}/test', name: 'xplaya_admin_connector_operation_test', methods: ['POST'])]
    #[IsGranted('xplaya.connectorManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_connector_operation_test', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $operation = $this->connectors->findOperation($id);
            $connector = $this->connectors->find($operation->connectorId);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        $values = [];
        $typed = $request->request->all('values');
        foreach ($operation->params as $param) {
            $value = $typed[$param->name] ?? '';
            $values[$param->name] = is_string($value) ? $value : '';
        }

        $issues = [];
        $test = ['values' => $values, 'sent' => false, 'request' => null, 'response' => null];
        try {
            if ($request->request->get('mode') === 'send') {
                $result = $this->connectors->sendOperationTest($id, $values);
                $outbound = $result['request'];
                $test['sent'] = true;
                $test['response'] = $result['response'];
            } else {
                $outbound = $this->connectors->previewOperation($id, $values);
            }
            $test['request'] = ['method' => $outbound->method, 'url' => $outbound->url, 'headers' => $outbound->maskedHeaders(), 'body' => $outbound->body];
        } catch (InvalidConnectorException $e) {
            $issues = $e->problems;
        }

        return new Response($this->twig->render('@XplayaCore/admin/connectors/operation_form.html.twig', [
            'connector' => $connector,
            'existing' => $operation,
            'form' => [
                'code' => $operation->code,
                'label' => $operation->label,
                'method' => $operation->method,
                'pathTemplate' => $operation->pathTemplate,
                'params' => $operation->paramsText(),
                'query' => $operation->queryText(),
                'body' => $operation->bodyText(),
                'successCodes' => $operation->successCodesText(),
            ],
            'issues' => [],
            'testIssues' => $issues,
            'methods' => ConnectorOperation::METHODS,
            'test' => $test,
        ]));
    }
}
