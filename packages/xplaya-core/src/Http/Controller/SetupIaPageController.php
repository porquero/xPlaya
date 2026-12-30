<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\AiSetup;
use Xplaya\Core\Access\Contract\AiProviderInfoInterface;
use Xplaya\Core\Access\Contract\ExecutedSetupPlanGatewayInterface;
use Xplaya\Core\Http\SetupIa\SetupIaPresenter;
use Xplaya\Core\Http\SetupIa\SetupIaRunStore;

/**
 * GET /admin/setup-ia - la pantalla "Setup IA" (B051): instrucción, plan,
 * aceptar/modificar y ejecutar. Esta ronda no tiene IA todavía: el plan se
 * pega a mano (o se carga un ejemplo) y se valida y ejecuta de verdad.
 *
 * Si la sesión ya trae un plan en ejecución (se recargó la página a medias),
 * lo devuelve a la pantalla para continuarlo en vez de perderlo de vista.
 */
#[AsController]
final class SetupIaPageController
{
    private const SAMPLES = [
        ['key' => 'carniceria', 'label' => 'Plan válido: inventario de una carnicería', 'file' => 'ejemplo-carniceria.json'],
        ['key' => 'errores', 'label' => 'Plan con errores (para ver cómo se muestran)', 'file' => 'ejemplo-con-errores.json'],
        ['key' => 'sistema', 'label' => 'Plan que choca con una tabla del sistema (V7)', 'file' => 'ejemplo-tabla-del-sistema.json'],
    ];

    public function __construct(
        private readonly SetupIaRunStore $runs,
        private readonly SetupIaPresenter $presenter,
        private readonly Environment $twig,
        private readonly AiProviderInfoInterface $ai,
        private readonly ExecutedSetupPlanGatewayInterface $history,
        private readonly AiSetup $aiSetup,
    ) {
    }

    #[Route(path: '/admin/setup-ia', name: 'xplaya_admin_setup_ia', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        $run = $this->runs->load($request);

        $samples = [];
        foreach (self::SAMPLES as $sample) {
            $path = dirname(__DIR__, 2) . '/Resources/setup_ia/' . $sample['file'];
            $text = is_file($path) ? file_get_contents($path) : false;
            if ($text !== false) {
                $samples[] = ['key' => $sample['key'], 'label' => $sample['label'], 'plan' => $text];
            }
        }

        $executedPlans = [];
        foreach ($this->history->findAll() as $item) {
            $decoded = json_decode($item['planJson'], true);
            $item['planJson'] = is_array($decoded)
                ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : $item['planJson'];
            $executedPlans[] = $item;
        }

        return new Response($this->twig->render('@XplayaCore/admin/setup_ia/index.html.twig', [
            'executedPlans' => $executedPlans,
            'samples' => $samples,
            'aiProvider' => $this->ai->describe(),
            // Offered until a first plan has been run.
            'preparedInstruction' => $executedPlans === [] ? $this->aiSetup->preparedInstruction() : '',
            'initialState' => $run !== null ? $this->presenter->state($run) : null,
            'initialPlan' => $run !== null
                ? json_encode($run->plan->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null,
        ]));
    }
}
