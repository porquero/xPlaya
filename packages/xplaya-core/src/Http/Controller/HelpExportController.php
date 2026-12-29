<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\HelpAdministrator;
use Xplaya\Core\Http\HelpAccess;

/** GET /admin/help/{id}/export - one entry as a YAML file, in the same shape a seed file uses. */
#[AsController]
final class HelpExportController
{
    public function __construct(
        private readonly HelpAdministrator $help,
        private readonly HelpAccess $access,
    ) {
    }

    #[Route(path: '/admin/help/{id}/export', name: 'xplaya_admin_help_export', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $id): Response
    {
        $this->access->assertCanManage();

        $entry = $this->help->find($id) ?? throw new NotFoundHttpException('La ayuda no existe.');

        return new Response($this->help->export($id), Response::HTTP_OK, [
            'Content-Type' => 'text/yaml; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="ayuda-' . $entry->key . '.yaml"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
