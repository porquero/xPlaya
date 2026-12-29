<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type}/import/template - an empty CSV whose first row is the
 * header the importer expects: the labels of the fields the person may fill.
 * Same BOM and ';' separator as the export, so a spreadsheet opens it right.
 */
#[AsController]
final class EntityImportTemplateController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly GlobalPermissionResolver $globalPermissions,
        private readonly Labels $labels,
    ) {
    }

    #[Route(path: '/entities/{type}/import/template', name: 'xplaya_entity_import_template', methods: ['GET'], priority: 10)]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        if (!$this->globalPermissions->grants($actor, GlobalPermission::Import)) {
            throw new AccessDeniedException('No tiene permiso para importar registros.');
        }

        $meta = $this->entities->get($type);
        $headers = [];
        foreach ($this->dataAccess->creatableFieldNames($type, $actor) as $name) {
            $type_ = $meta->fieldByLogicalName($name)?->type;
            if ($type_ === FieldType::File || $type_ === FieldType::Files || $type_ === FieldType::Matrix) {
                continue;
            }
            $headers[] = $this->labels->field($type, $name);
        }

        $stream = fopen('php://temp', 'r+b');
        fputcsv($stream, $headers, ';', '"', '');
        rewind($stream);

        $response = new Response("\xEF\xBB\xBF" . stream_get_contents($stream));
        fclose($stream);
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'plantilla-' . $type . '.csv'));

        return $response;
    }
}
