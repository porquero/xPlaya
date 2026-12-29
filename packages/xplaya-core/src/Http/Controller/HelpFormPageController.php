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
use Twig\Environment;
use Xplaya\Core\Access\Help\InvalidHelpException;
use Xplaya\Core\Admin\HelpAdministrator;
use Xplaya\Core\Http\HelpAccess;

/**
 * GET/POST /admin/help/new and /admin/help/{id}/edit - one screen for both. An
 * entry is edited whole, as YAML. What was typed is shown again, with every
 * problem found, when it is refused.
 */
#[AsController]
final class HelpFormPageController
{
    public function __construct(
        private readonly HelpAdministrator $help,
        private readonly HelpAccess $access,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/help/new', name: 'xplaya_admin_help_new', methods: ['GET', 'POST'], defaults: ['id' => null])]
    #[Route(path: '/admin/help/{id}/edit', name: 'xplaya_admin_help_edit', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, ?string $id): Response
    {
        $this->access->assertCanManage();

        $existing = null;
        if ($id !== null) {
            $existing = $this->help->find($id) ?? throw new NotFoundHttpException('La ayuda no existe.');
        }

        if (!$request->isMethod('POST')) {
            return $this->render($existing === null ? $this->help->template() : $this->help->export($existing->id), [], $existing);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_help_form', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $yaml = (string) $request->request->get('yaml', '');

        try {
            if ($existing === null) {
                $newId = $this->help->create($yaml);
                $request->getSession()->getFlashBag()->add('success', 'Ayuda creada.');

                return new RedirectResponse($this->router->generate('xplaya_admin_help_edit', ['id' => $newId]));
            }

            $this->help->update($existing->id, $yaml);
            $request->getSession()->getFlashBag()->add('success', 'Ayuda guardada.');

            return new RedirectResponse($this->router->generate('xplaya_admin_help_edit', ['id' => $existing->id]));
        } catch (InvalidHelpException $e) {
            return $this->render($yaml, $e->issues, $existing, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /** @param list<string> $issues */
    private function render(string $yaml, array $issues, ?\Xplaya\Core\Access\Help\HelpEntry $existing, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render('@XplayaCore/admin/help/form.html.twig', [
            'yaml' => $yaml,
            'issues' => $issues,
            'entry' => $existing,
        ]), $status);
    }
}
