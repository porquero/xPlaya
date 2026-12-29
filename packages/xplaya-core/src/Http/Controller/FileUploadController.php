<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Exception\StorageUnavailableException;
use Xplaya\Core\Access\FileUploads;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /files/upload - receives the file picked in a file field and answers
 * with the id to put in the field. The file stays waiting until the record is
 * saved; FileUploads decides everything about who may and what is accepted.
 */
#[AsController]
final class FileUploadController
{
    public function __construct(
        private readonly FileUploads $uploads,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/files/upload', name: 'xplaya_file_upload', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): JsonResponse
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_file_upload', (string) $request->request->get('_csrf_token')))) {
            return new JsonResponse(['error' => 'La sesión expiró, recarga la página.'], 400);
        }

        $file = $request->files->get('file');
        if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile || !$file->isValid()) {
            return new JsonResponse(['error' => 'No se recibió el archivo (puede superar el máximo del servidor).'], 400);
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $recordId = (string) $request->request->get('recordId', '');

        try {
            $id = $this->uploads->upload(
                (string) $request->request->get('entity'),
                $recordId === '' ? null : $recordId,
                (string) $request->request->get('field'),
                $file->getClientOriginalName(),
                $file->getPathname(),
                $actor,
            );
        } catch (AccessException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        } catch (StorageUnavailableException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 503);
        }

        return new JsonResponse(['id' => $id, 'name' => $file->getClientOriginalName(), 'size' => $file->getSize()]);
    }
}
