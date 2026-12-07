<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Dashboard\Report;
use Xplaya\Core\Access\Dashboard\ReportRunner;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Admin\ReportAdministrator;
use Xplaya\Core\Http\ReportFormParser;
use Xplaya\Core\Http\ReportResultPresenter;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /admin/reports/preview - what the report form describes, run for the
 * administrator with their own permissions and shown in a new tab, without
 * saving anything. A definition that cannot work lists its problems instead of
 * running.
 */
#[AsController]
final class ReportPreviewController
{
    public function __construct(
        private readonly ReportAdministrator $reports,
        private readonly ReportRunner $runner,
        private readonly ReportResultPresenter $presenter,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/reports/preview', name: 'xplaya_admin_report_preview', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_report_form', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $entityName = trim((string) $request->request->get('entityName', ''));
        if (!$this->entities->has($entityName)) {
            throw new NotFoundHttpException(sprintf('No existe la entidad "%s".', $entityName));
        }

        $definition = ReportFormParser::definitionFrom($request->request->all(), $this->entities->get($entityName));
        $name = trim((string) $request->request->get('name', '')) ?: 'Vista previa';
        $issues = $this->reports->definitionIssues($entityName, $definition);
        $error = null;
        $panel = null;

        if ($issues === []) {
            try {
                $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
                $panel = [
                    'name' => $name,
                    'drillDown' => false,
                    'result' => $this->presenter->present($this->runner->run(new Report('preview', $name, $entityName, $definition), $actor), $actor),
                ];
            } catch (AccessException $e) {
                $error = 'Con tus permisos no puedes leer algo que usa este informe: ' . $e->getMessage();
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/reports/preview.html.twig', [
            'name' => $name,
            'entityName' => $entityName,
            'issues' => $issues,
            'error' => $error,
            'panel' => $panel,
        ]));
    }
}
