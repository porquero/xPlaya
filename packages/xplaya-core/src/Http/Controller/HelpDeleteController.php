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
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Help\InvalidHelpException;
use Xplaya\Core\Admin\HelpAdministrator;
use Xplaya\Core\Http\HelpAccess;

/** POST /admin/help/{id}/delete - soft delete; refused while another entry continues into this one. */
#[AsController]
final class HelpDeleteController
{
    public function __construct(
        private readonly HelpAdministrator $help,
        private readonly HelpAccess $access,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/help/{id}/delete', name: 'xplaya_admin_help_delete', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $id): Response
    {
        $this->access->assertCanManage();

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_help_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $this->help->delete($id);
            $request->getSession()->getFlashBag()->add('success', 'Ayuda borrada.');
        } catch (InvalidHelpException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_help'));
    }
}
