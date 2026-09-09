<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET /admin/schema/entities/{entity}/type-change-jobs/{job}
 * (B008) - el equivalente web de `xplaya:schema:job-status`:
 * muestra en qué quedó el backfill de un cambio de tipo (SchemaJob, la
 * misma fila que llena BackfillFieldBatchHandler) y, recién cuando está
 * "applied", ofrece el botón de "contract" - la misma separación
 * deliberada entre "el backfill terminó" y "el campo viejo se retira" que
 * ya tiene el flujo de consola (la contracción la confirma el
 * administrador, nunca es automática).
 *
 * {entity} es solo para el breadcrumb y el link de "volver" -
 * jobStatus() no lo necesita (el id del job ya es único por sí solo),
 * igual que xplaya:schema:job-status tampoco pide la entidad.
 */
#[AsController]
final class SchemaTypeChangeJobPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/type-change-jobs/{job}', name: 'xplaya_admin_schema_type_change_job', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, string $job): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        try {
            $schemaJob = $this->synchronizer->jobStatus($job);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/type_change_job.html.twig', [
            'entity' => $entity,
            'job' => $schemaJob,
        ]));
    }
}
