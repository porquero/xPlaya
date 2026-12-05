<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\PrintTemplateAdministrator;

/** GET /admin/print-templates - the print templates, grouped by entity. Creating and editing go through PrintTemplateFormPageController. */
#[AsController]
final class PrintTemplateListPageController
{
    public function __construct(
        private readonly PrintTemplateAdministrator $templates,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/print-templates', name: 'xplaya_admin_print_templates', methods: ['GET'])]
    #[IsGranted('xplaya.printTemplateManage')]
    public function __invoke(): Response
    {
        return new Response($this->twig->render('@XplayaCore/admin/print_templates/list.html.twig', [
            'templates' => $this->templates->all(),
        ]));
    }
}
