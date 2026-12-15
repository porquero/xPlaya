<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Connector\ConnectorOperation;
use Xplaya\Core\Access\Contract\PullGatewayInterface;
use Xplaya\Core\Admin\ConnectorAdministrator;

/**
 * GET /admin/connectors/pulls - the scheduled reads from external systems:
 * when each runs next and how its latest runs went.
 */
#[AsController]
final class ConnectorPullsPageController
{
    private const RUNS_SHOWN = 5;

    public function __construct(
        private readonly ConnectorAdministrator $connectors,
        private readonly PullGatewayInterface $pulls,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/connectors/pulls', name: 'xplaya_admin_connector_pulls', methods: ['GET'])]
    #[IsGranted('xplaya.connectorManage')]
    public function __invoke(): Response
    {
        $overview = $this->pulls->overview(self::RUNS_SHOWN);

        $rows = [];
        foreach ($this->connectors->all() as $connector) {
            foreach ($this->connectors->operationsFor($connector->id) as $operation) {
                if ($operation->kind === ConnectorOperation::KIND_PULL && $operation->pull !== null) {
                    $rows[] = ['connector' => $connector, 'operation' => $operation, 'state' => $overview[$operation->id] ?? null];
                }
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/connectors/pulls.html.twig', ['rows' => $rows]));
    }
}
