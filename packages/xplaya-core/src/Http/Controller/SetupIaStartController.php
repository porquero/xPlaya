<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\SetupIa\PlanRun;
use Xplaya\Core\Admin\SetupIa\SetupPlanChecker;
use Xplaya\Core\Http\SetupIa\SetupIaPayload;
use Xplaya\Core\Http\SetupIa\SetupIaPresenter;
use Xplaya\Core\Http\SetupIa\SetupIaRunStore;

/**
 * POST /admin/setup-ia/start - acepta un plan: lo vuelve a revisar con las
 * mismas reglas que "Validar" y, si no tiene errores, lo deja en la sesión
 * como un plan sin ejecutar. NO ejecuta ninguna operación: cada una la pide
 * la pantalla con /step. Reemplaza cualquier plan anterior de la sesión.
 */
#[AsController]
final class SetupIaStartController
{
    public function __construct(
        private readonly SetupIaPayload $payload,
        private readonly SetupPlanChecker $checker,
        private readonly SetupIaRunStore $runs,
        private readonly SetupIaPresenter $presenter,
    ) {
    }

    #[Route(path: '/admin/setup-ia/start', name: 'xplaya_admin_setup_ia_start', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): JsonResponse
    {
        $result = $this->checker->check($this->payload->planText($this->payload->read($request)));

        if (!$result->isValid() || $result->plan === null) {
            return new JsonResponse(['error' => 'El plan tiene errores; corrígelos antes de ejecutarlo.', 'issues' => $this->presenter->issues($result->issues)], 422);
        }

        $run = new PlanRun($result->plan);
        $this->runs->save($request, $run);

        return new JsonResponse(['state' => $this->presenter->state($run)]);
    }
}
