<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\ConnectorAdministrator;
use Xplaya\Core\Admin\OutboundCallAdministrator;

/**
 * GET /admin/connectors/calls - the queue of calls to external systems and how
 * each one went. The body and the answer can hold personal data, which is why
 * only who may manage connectors sees this page.
 */
#[AsController]
final class ConnectorCallsPageController
{
    public function __construct(
        private readonly OutboundCallAdministrator $calls,
        private readonly ConnectorAdministrator $connectors,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/connectors/calls', name: 'xplaya_admin_connector_calls', methods: ['GET'])]
    #[IsGranted('xplaya.connectorManage')]
    public function __invoke(Request $request): Response
    {
        $status = (string) $request->query->get('status', '');
        $connector = (string) $request->query->get('connector', '');
        $page = max(1, (int) $request->query->get('page', 1));

        $names = [];
        foreach ($this->connectors->all() as $c) {
            $names[$c->id] = $c->label;
        }

        $result = $this->calls->page($status !== '' ? $status : null, $connector !== '' ? $connector : null, $page);

        return new Response($this->twig->render('@XplayaCore/admin/connectors/calls.html.twig', [
            'rows' => $result['rows'],
            'hasMore' => $result['hasMore'],
            'page' => $page,
            'status' => $status,
            'connector' => $connector,
            'statuses' => OutboundCallAdministrator::STATUSES,
            'connectorNames' => $names,
        ]));
    }
}
