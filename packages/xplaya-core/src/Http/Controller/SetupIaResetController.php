<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Http\SetupIa\SetupIaPayload;
use Xplaya\Core\Http\SetupIa\SetupIaRunStore;

/** POST /admin/setup-ia/reset - descarta el plan de la sesión ("Nuevo plan"). Lo ya aplicado al sistema se queda. */
#[AsController]
final class SetupIaResetController
{
    public function __construct(
        private readonly SetupIaPayload $payload,
        private readonly SetupIaRunStore $runs,
    ) {
    }

    #[Route(path: '/admin/setup-ia/reset', name: 'xplaya_admin_setup_ia_reset', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): JsonResponse
    {
        $this->payload->read($request);
        $this->runs->clear($request);

        return new JsonResponse(['ok' => true]);
    }
}
