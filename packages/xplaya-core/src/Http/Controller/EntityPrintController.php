<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Print\PrintException;
use Xplaya\Core\Access\Print\PrintTemplateNotFoundException;
use Xplaya\Core\Access\Print\RecordPrinter;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type}/{id}/print/{templateId} - the record as a PDF. It
 * takes the global `print` permission and, on top of it, being able to read
 * the record: everything is read as the person asking, so a printout never
 * shows more than the screen does. The PDF opens in the browser;
 * `?download=1` makes it a download.
 */
#[AsController]
final class EntityPrintController
{
    public function __construct(
        private readonly RecordPrinter $printer,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly GlobalPermissionResolver $globalPermissions,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/print/{templateId}', name: 'xplaya_entity_print', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, string $templateId, Request $request): Response
    {
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        if (!$this->globalPermissions->grants($actor, GlobalPermission::Print)) {
            throw new AccessDeniedException('No tienes permiso para imprimir registros.');
        }

        try {
            $document = $this->printer->print($templateId, $type, $id, $actor);
        } catch (PrintTemplateNotFoundException $e) {
            throw new NotFoundHttpException($e->getMessage());
        } catch (PrintException $e) {
            return new Response($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return new Response($document->pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->query->getBoolean('download') ? 'attachment' : 'inline') . '; filename="' . $document->fileName . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
