<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Dashboard\ReportRunner;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Admin\ReportAdministrator;
use Xplaya\Core\Http\ReportResultPresenter;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type}/{id}/report-cells/{reportId}/data - what a report drawn
 * inside a record shows, as JSON. The report is served only when the detail
 * layout of the entity has a cell for it and the report's entity has a
 * relation towards that entity; the record is read with the viewer's own
 * permissions and is what ties the report, so the browser never sends a filter of its own.
 */
#[AsController]
final class ReportCellDataController
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly ReportAdministrator $reports,
        private readonly ReportRunner $runner,
        private readonly ReportResultPresenter $presenter,
        private readonly DataAccessInterface $dataAccess,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/report-cells/{reportId}/data', name: 'xplaya_report_cell_data', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, string $reportId): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('No existe la entidad "%s".', $type));
        }

        $placed = false;
        foreach ($this->entities->get($type)->detailLayout->rows as $row) {
            foreach ($row->cells as $cell) {
                $placed = $placed || ($cell->isReport() && $cell->name === $reportId);
            }
        }

        try {
            $report = $this->reports->find($reportId);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
        $contextField = $this->reports->contextFieldFor($report, $type);
        if (!$placed || $contextField === null) {
            throw new NotFoundHttpException('Este informe no se muestra en ese registro.');
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        try {
            if ($this->dataAccess->find($type, $id, $actor) === null) {
                throw new NotFoundHttpException('No existe el registro.');
            }
            $result = $this->runner->run($report, $actor, null, null, $contextField, $id);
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
