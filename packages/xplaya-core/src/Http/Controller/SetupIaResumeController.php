<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\SetupIa\SetupPlanParser;
use Xplaya\Core\Http\SetupIa\SetupIaPayload;
use Xplaya\Core\Http\SetupIa\SetupIaPresenter;
use Xplaya\Core\Http\SetupIa\SetupIaRunStore;

/**
 * POST /admin/setup-ia/resume - después de un fallo, el usuario corrige el
 * plan y reanuda. Las operaciones ya hechas no se pueden alterar (sus efectos
 * ya están en el sistema); el resto sí. Aquí solo se lee el plan y se guarda
 * el avance: la revalidación contra el esquema real ocurre en cada /step.
 */
#[AsController]
final class SetupIaResumeController
{
    public function __construct(
        private readonly SetupIaPayload $payload,
        private readonly SetupPlanParser $parser,
        private readonly SetupIaRunStore $runs,
        private readonly SetupIaPresenter $presenter,
    ) {
    }

    #[Route(path: '/admin/setup-ia/resume', name: 'xplaya_admin_setup_ia_resume', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): JsonResponse
    {
        $data = $this->payload->read($request);

        $run = $this->runs->load($request);
        if ($run === null) {
            return new JsonResponse(['error' => 'No hay un plan en ejecución en esta sesión.'], 409);
        }

        $parsed = $this->parser->parse($this->payload->planText($data));
        if ($parsed->plan === null) {
            return new JsonResponse(['error' => 'El plan editado no se pudo leer.', 'issues' => $this->presenter->issues($parsed->issues)], 422);
        }

        try {
            $run = $run->withEditedPlan($parsed->plan);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage(), 'issues' => []], 422);
        }

        $this->runs->save($request, $run);

        return new JsonResponse(['state' => $this->presenter->state($run)]);
    }
}
