<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Http\RelatedGridPayload;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /entities/{type}/{id}/relations/{relationName}/grid - guarda de una
 * vez lo que se editó en la grilla de registros hijos: filas cambiadas,
 * filas nuevas y filas marcadas para borrar. Cada fila pasa por el mismo
 * DataAccess::update()/create()/delete() que el formulario del hijo, con los
 * permisos de quien guarda, una por una: lo que falla se informa por fila y
 * no frena a las demás.
 */
#[AsController]
final class EntityRelatedGridSaveController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/relations/{relationName}/grid', name: 'xplaya_entity_related_grid_save', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, string $relationName, Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return new JsonResponse(['error' => 'Solicitud no válida.'], 400);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_related_grid_save', (string) ($body['_csrf_token'] ?? '')))) {
            return new JsonResponse(['error' => 'Sesión vencida: recarga la página.'], 403);
        }

        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $meta = $this->entities->get($type);
        $relation = $meta->relation($relationName);
        if ($relation === null || $relation->type !== RelationType::HasMany || $relation->viaTable !== null || !$relation->gridEdit) {
            throw new NotFoundHttpException(sprintf('"%s" has no editable grid for "%s".', $type, $relationName));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        if ($this->dataAccess->find($type, $id, $actor) === null) {
            throw new NotFoundHttpException(sprintf('%s#%s not found.', $type, $id));
        }

        try {
            $this->dataAccess->assertRelationUnlocked($type, $id, $relationName, $actor);
        } catch (AccessException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 403);
        }

        $childType = $relation->targetEntity;
        $childMeta = $this->entities->get($childType);
        $fk = $relation->counterpartName !== null ? $relation->counterpartName . 'Id' : null;
        if ($fk === null) {
            foreach ($childMeta->relations as $candidate) {
                if ($candidate->type === RelationType::BelongsTo && $candidate->targetEntity === $type) {
                    $fk = $candidate->name . 'Id';
                    break;
                }
            }
        }
        if ($fk === null) {
            throw new NotFoundHttpException('The relation has no foreign key field.');
        }

        $saved = 0;
        $errors = [];

        foreach ((array) ($body['rows'] ?? []) as $childId => $fields) {
            $childId = (string) $childId;
            if (!is_array($fields)) {
                continue;
            }
            try {
                $current = $this->dataAccess->find($childType, $childId, $actor);
                if ($current === null || (string) ($current[$fk] ?? '') !== $id) {
                    $errors[$childId] = ['Este registro ya no pertenece a este padre.'];
                    continue;
                }
                $editable = $this->dataAccess->editableFieldNames($childType, $childId, $actor);
                $changes = RelatedGridPayload::onlyChanges(RelatedGridPayload::fromInput($childMeta, $fields, $editable), $current);
                if ($changes === []) {
                    continue;
                }
                $this->dataAccess->update($childType, $childId, $changes, $actor);
                ++$saved;
            } catch (AccessException | \InvalidArgumentException | \DomainException $e) {
                $errors[$childId] = [$e->getMessage()];
            }
        }

        foreach ((array) ($body['new'] ?? []) as $key => $fields) {
            $key = (string) $key;
            if (!is_array($fields)) {
                continue;
            }
            try {
                $creatable = $this->dataAccess->creatableFieldNames($childType, $actor);
                $data = RelatedGridPayload::fromInput($childMeta, $fields, $creatable);
                $data[$fk] = $id;
                $this->dataAccess->create($childType, $data, $actor);
                ++$saved;
            } catch (AccessException | \InvalidArgumentException | \DomainException $e) {
                $errors[$key] = [$e->getMessage()];
            }
        }

        foreach ((array) ($body['delete'] ?? []) as $childId) {
            $childId = (string) $childId;
            try {
                $current = $this->dataAccess->find($childType, $childId, $actor);
                if ($current === null || (string) ($current[$fk] ?? '') !== $id) {
                    $errors[$childId] = ['Este registro ya no pertenece a este padre.'];
                    continue;
                }
                $this->dataAccess->delete($childType, $childId, $actor);
                ++$saved;
            } catch (AccessException | \InvalidArgumentException | \DomainException $e) {
                $errors[$childId] = [$e->getMessage()];
            }
        }

        return new JsonResponse(['saved' => $saved, 'errors' => (object) $errors]);
    }
}
