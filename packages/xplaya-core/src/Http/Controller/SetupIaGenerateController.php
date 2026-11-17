<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\AiProviderInfoInterface;
use Xplaya\Core\Access\Exception\AiUnavailableException;
use Xplaya\Core\Admin\SetupIa\PlanGeneratorInterface;
use Xplaya\Core\Http\SetupIa\SetupIaPayload;
use Xplaya\Core\Http\SetupIa\SetupIaPresenter;

/**
 * POST /admin/setup-ia/generate - paso 1: la IA propone un plan a partir de
 * la instrucción. No guarda ni ejecuta nada: devuelve el texto del plan para
 * que la pantalla lo muestre en el editor, donde se valida y se acepta como
 * cualquier otro. Si el plan sigue con problemas tras el reintento, se
 * devuelve igual (con sus problemas) para que se corrija a mano.
 */
#[AsController]
final class SetupIaGenerateController
{
    public function __construct(
        private readonly SetupIaPayload $payload,
        private readonly PlanGeneratorInterface $generator,
        private readonly SetupIaPresenter $presenter,
        private readonly AiProviderInfoInterface $ai,
    ) {
    }

    #[Route(path: '/admin/setup-ia/generate', name: 'xplaya_admin_setup_ia_generate', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): JsonResponse
    {
        $data = $this->payload->read($request);

        // La IA puede tardar un minuto o más: se libera la sesión para no
        // bloquear otras pestañas del mismo usuario mientras tanto.
        if ($request->hasSession()) {
            $request->getSession()->save();
        }
        @set_time_limit(600);

        try {
            $result = $this->generator->generate($this->payload->instructionText($data));
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        } catch (AiUnavailableException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 502);
        }

        return new JsonResponse([
            'plan' => $result->planText,
            'valid' => $result->isValid(),
            'attempts' => $result->attempts,
            'provider' => $this->ai->describe(),
            'issues' => $this->presenter->issues($result->issues),
        ]);
    }
}
