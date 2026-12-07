<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Dashboard\ReportPlacement;
use Xplaya\Core\Access\Dashboard\ReportRunner;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Admin\ReportAdministrator;
use Xplaya\Core\Admin\ReportPlacementAdministrator;
use Xplaya\Core\Http\ReportResultPresenter;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /report-placements/{id}/data - what a report placed above a detail or a
 * list shows the person who asks, as JSON. A report is served only through a
 * placement that exists. Above a detail the record comes in `recordId`: the
 * server confirms the person may read it and ties the report to it, so the
 * browser never sends a filter of its own.
 */
#[AsController]
final class ReportPlacementDataController
{
    public function __construct(
        private readonly ReportPlacementAdministrator $placements,
        private readonly ReportAdministrator $reports,
        private readonly ReportRunner $runner,
        private readonly ReportResultPresenter $presenter,
        private readonly DataAccessInterface $dataAccess,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/report-placements/{id}/data', name: 'xplaya_report_placement_data', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $id, Request $request): Response
    {
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        try {
            $placement = $this->placements->find($id);
            $report = $this->reports->find($placement->reportId);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        $recordId = null;
        if ($placement->destination === ReportPlacement::ABOVE_DETAIL) {
            $recordId = (string) $request->query->get('recordId', '');
            try {
                if ($recordId === '' || $this->dataAccess->find($placement->entityName, $recordId, $actor) === null) {
                    throw new NotFoundHttpException('No existe el registro.');
                }
            } catch (AccessException) {
                return new JsonResponse(['error' => 'Con tus permisos no puedes ver este registro.'], Response::HTTP_FORBIDDEN);
            }
        }

        try {
            $result = $this->runner->run($report, $actor, null, null, $recordId);
        } catch (AccessException) {
            return new JsonResponse(['error' => 'Con tus permisos no puedes ver este informe.'], Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse([
            'kind' => 'report',
            'reportId' => $report->id,
            'name' => $report->name,
            'drillDown' => false,
            'result' => $this->presenter->present($result, $actor),
        ]);
    }
}
