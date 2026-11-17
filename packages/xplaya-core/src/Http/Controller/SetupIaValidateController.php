<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\SetupIa\SetupPlanChecker;
use Xplaya\Core\Http\SetupIa\SetupIaPayload;
use Xplaya\Core\Http\SetupIa\SetupIaPresenter;

/**
 * POST /admin/setup-ia/validate - revisa el texto de un plan contra el
 * esquema real sin guardar ni ejecutar nada. Responde 200 aunque el plan
 * tenga errores: los errores SON el resultado, no una falla de la solicitud.
 */
#[AsController]
final class SetupIaValidateController
{
    public function __construct(
        private readonly SetupIaPayload $payload,
        private readonly SetupPlanChecker $checker,
        private readonly SetupIaPresenter $presenter,
    ) {
    }

    #[Route(path: '/admin/setup-ia/validate', name: 'xplaya_admin_setup_ia_validate', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): JsonResponse
    {
        $result = $this->checker->check($this->payload->planText($this->payload->read($request)));

        return new JsonResponse([
            'valid' => $result->isValid(),
            'issues' => $this->presenter->issues($result->issues),
            'summary' => $result->plan?->summary,
            'module' => $result->plan?->module['name'] ?? null,
            'operationCount' => $result->plan !== null ? count($result->plan->operations) : null,
            'assumptions' => $result->plan?->assumptions ?? [],
            'unsupported' => $result->plan?->unsupported ?? [],
        ]);
    }
}
