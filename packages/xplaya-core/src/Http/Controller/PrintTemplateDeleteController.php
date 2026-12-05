<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\PrintTemplateAdministrator;

/** POST /admin/print-templates/{id}/delete - soft delete. */
#[AsController]
final class PrintTemplateDeleteController
{
    public function __construct(
        private readonly PrintTemplateAdministrator $templates,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/print-templates/{id}/delete', name: 'xplaya_admin_print_template_delete', methods: ['POST'])]
    #[IsGranted('xplaya.printTemplateManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_print_template_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $this->templates->delete($id);
            $request->getSession()->getFlashBag()->add('success', 'Plantilla borrada.');
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_print_templates'));
    }
}
