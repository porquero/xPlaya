<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\FileGatewayInterface;
use Xplaya\Core\Access\Contract\FileStorageInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Exception\StorageUnavailableException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FileList;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /files/{id} - downloads a file, only for someone who can read the
 * record it belongs to (and that field of it). Never a public address: on S3
 * it redirects to a link that lasts a few minutes, on disk it streams.
 */
#[AsController]
final class FileDownloadController
{
    private const LINK_SECONDS = 120;

    public function __construct(
        private readonly FileGatewayInterface $files,
        private readonly FileStorageInterface $storage,
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/files/{id}', name: 'xplaya_file_download', methods: ['GET'], requirements: ['id' => '(?!upload$)[A-Za-z0-9_-]{1,24}'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $id): Response
    {
        $file = $this->files->find($id) ?? throw new NotFoundHttpException('Archivo no encontrado.');
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        if ($file['recordId'] === null) {
            // Still waiting for its record to be saved: only who uploaded it.
            if ($file['uploadedById'] !== $actor->userId) {
                throw new NotFoundHttpException('Archivo no encontrado.');
            }
        } else {
            $field = $this->entities->has($file['entity']) ? $this->entities->get($file['entity'])->fieldByLogicalName($file['field']) : null;
            try {
                $record = $this->dataAccess->find($file['entity'], $file['recordId'], $actor);
            } catch (AccessException) {
                $record = null;
            }
            // find() leaves out a field the actor may not read.
            if ($field === null || !in_array($field->type, [FieldType::File, FieldType::Files], true) || $record === null || !in_array($id, FileList::parse($record[$file['field']] ?? null), true)) {
                throw new NotFoundHttpException('Archivo no encontrado.');
            }
        }

        try {
            $url = $this->storage->temporaryUrl($file['storageKey'], self::LINK_SECONDS, $file['originalName'], $file['mimeType']);
            if ($url !== null) {
                return new RedirectResponse($url);
            }
            $stream = $this->storage->read($file['storageKey']);
        } catch (StorageUnavailableException $e) {
            return new Response($e->getMessage(), 503);
        }

        $response = new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        });
        $response->headers->set('Content-Type', $file['mimeType']);
        $response->headers->set('Content-Length', (string) $file['size']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file['originalName'], 'archivo'));

        return $response;
    }
}
