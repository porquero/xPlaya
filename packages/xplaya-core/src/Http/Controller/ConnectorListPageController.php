<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\ConnectorAdministrator;

/** GET /admin/connectors - the external systems xPlaya talks to. Creating and editing go through ConnectorFormPageController. */
#[AsController]
final class ConnectorListPageController
{
    public function __construct(
        private readonly ConnectorAdministrator $connectors,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/connectors', name: 'xplaya_admin_connectors', methods: ['GET'])]
    #[IsGranted('xplaya.connectorManage')]
    public function __invoke(): Response
    {
        return new Response($this->twig->render('@XplayaCore/admin/connectors/list.html.twig', [
            'connectors' => $this->connectors->all(),
            'operationCounts' => $this->connectors->operationCounts(),
        ]));
    }
}
