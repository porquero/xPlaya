<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\SetupIa\SetupPlanExecutor;
use Xplaya\Core\Http\SetupIa\SetupIaPayload;
use Xplaya\Core\Http\SetupIa\SetupIaPresenter;
use Xplaya\Core\Http\SetupIa\SetupIaRunStore;

/**
 * POST /admin/setup-ia/step - ejecuta UNA operación del plan de la sesión
 * (la siguiente pendiente, o reintenta la fallida) y devuelve el avance. La
 * pantalla lo llama en bucle hasta que el plan termina o una operación falla;
 * una operación por solicitud evita topes de tiempo de PHP en planes largos.
 */
#[AsController]
final class SetupIaStepController
{
    public function __construct(
        private readonly SetupIaPayload $payload,
        private readonly SetupPlanExecutor $executor,
        private readonly SetupIaRunStore $runs,
        private readonly SetupIaPresenter $presenter,
    ) {
    }

    #[Route(path: '/admin/setup-ia/step', name: 'xplaya_admin_setup_ia_step', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): JsonResponse
    {
        $this->payload->read($request);

        $run = $this->runs->load($request);
        if ($run === null) {
            return new JsonResponse(['error' => 'No hay un plan en ejecución en esta sesión. Acepta un plan para empezar.'], 409);
        }

        $run = $this->executor->step($run);
        $this->runs->save($request, $run);

        return new JsonResponse(['state' => $this->presenter->state($run)]);
    }
}
