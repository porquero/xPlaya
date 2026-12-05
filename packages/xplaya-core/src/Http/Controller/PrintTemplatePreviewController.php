<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Print\PrintException;
use Xplaya\Core\Access\Print\PrintTemplateNotFoundException;
use Xplaya\Core\Access\Print\RecordPrinter;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Admin\PrintTemplateAdministrator;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /admin/print-templates/{id}/preview - the template printed over a real
 * record, for the administrator who is writing it: the record of `?record=`
 * or, without it, the first one the administrator can read. It reads with
 * the administrator's own permissions, like any printout, and works on a
 * template that is switched off.
 */
#[AsController]
final class PrintTemplatePreviewController
{
    public function __construct(
        private readonly PrintTemplateAdministrator $templates,
        private readonly RecordPrinter $printer,
        private readonly DataAccessInterface $dataAccess,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/admin/print-templates/{id}/preview', name: 'xplaya_admin_print_template_preview', methods: ['GET'])]
    #[IsGranted('xplaya.printTemplateManage')]
    public function __invoke(string $id, Request $request): Response
    {
        try {
            $template = $this->templates->find($id);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $recordId = trim((string) $request->query->get('record', ''));
        if ($recordId === '') {
            $first = $this->dataAccess->list($template->entityName, new QueryCriteria(limit: 1), $actor)->rows[0] ?? null;
            $recordId = is_array($first) && is_scalar($first['id'] ?? null) ? (string) $first['id'] : '';
        }
        if ($recordId === '') {
            return new Response('No hay ningún registro que puedas leer para probar la plantilla. Crea uno y vuelve a intentar.', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        try {
            $document = $this->printer->print($id, $template->entityName, $recordId, $actor, allowInactive: true);
        } catch (PrintTemplateNotFoundException $e) {
            return new Response($e->getMessage(), Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=utf-8']);
        } catch (PrintException $e) {
            return new Response($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return new Response($document->pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $document->fileName . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
