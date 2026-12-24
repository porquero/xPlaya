<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\AutomationAdministrator;
use Xplaya\Core\Http\AutomationDiagram;

/**
 * GET /admin/automations/{id}/diagram - the process an active rule belongs to,
 * with the active rules that run together with it. Clicking another rule in the
 * drawing shows that rule's process.
 */
#[AsController]
final class AutomationDiagramPageController
{
    public function __construct(
        private readonly AutomationAdministrator $automations,
        private readonly AutomationDiagram $diagram,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
    ) {
    }

    #[Route(path: '/admin/automations/{id}/diagram', name: 'xplaya_admin_automation_diagram', methods: ['GET'])]
    #[IsGranted('xplaya.automationManage')]
    public function __invoke(string $id): Response
    {
        try {
            $rule = $this->automations->find($id);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
        // The diagram shows what runs: a rule switched off is in none.
        if (!$rule['isActive']) {
            throw new NotFoundHttpException('The rule is not active.');
        }

        $diagrams = $this->diagram->build($rule, $this->automations->all());
        foreach ($diagrams as &$diagram) {
            $diagram['links'] = array_map(fn (string $ruleId): string => $this->router->generate('xplaya_admin_automation_diagram', ['id' => $ruleId]), $diagram['links']);
        }
        unset($diagram);

        return new Response($this->twig->render('@XplayaCore/admin/automations/diagram.html.twig', [
            'existing' => $rule,
            'diagrams' => $diagrams,
        ]));
    }
}
