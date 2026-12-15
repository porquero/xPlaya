<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Security\UserContextFactory;

/**
 * PUT /api/entities/{type}/external/{field}/{value} - creates the record, or
 * updates it if one already has this value in the identifier field, so another
 * system can push the same item again and again without duplicating it.
 *
 * The record is looked up through DataAccess as the caller, so a credential
 * that cannot read the existing record would not find it and would create a
 * second one: the credential used for this must be able to read and write
 * every record of the entity. More than one match is a conflict, never a guess.
 * The identifier is given in the path; a different value in the body is refused.
 */
#[AsController]
final class UpsertEntityByExternalIdController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/api/entities/{type}/external/{field}/{value}', name: 'xplaya_api_upsert_entity_by_external_id', methods: ['PUT'])]
    public function __invoke(string $type, string $field, string $value, Request $request): JsonResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $definition = $this->entities->get($type)->fieldByLogicalName($field);
        if ($definition === null || $definition->visibility !== FieldVisibility::Standard) {
            throw new BadRequestHttpException(sprintf('"%s" is not a field of "%s" that can identify a record.', $field, $type));
        }
        if (trim($value) === '') {
            throw new BadRequestHttpException('The identifier cannot be empty.');
        }

        $data = $request->toArray();
        if (array_key_exists($field, $data) && (!is_scalar($data[$field]) || (string) $data[$field] !== $value)) {
            throw new BadRequestHttpException(sprintf('"%s" in the body must match the identifier in the path.', $field));
        }
        unset($data[$field]);

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $found = $this->dataAccess->list($type, new QueryCriteria(filters: [$field => $value], limit: 2), $actor)->rows;

        if (count($found) > 1) {
            throw new ConflictHttpException(sprintf('More than one "%s" record has %s "%s"; the identifier is not unique.', $type, $field, $value));
        }

        if ($found !== []) {
            $id = (string) $found[0]['id'];
            $this->dataAccess->update($type, $id, $data, $actor);

            return new JsonResponse(['id' => $id, 'created' => false]);
        }

        $id = $this->dataAccess->create($type, $data + [$field => $value], $actor);

        return new JsonResponse(['id' => $id, 'created' => true], JsonResponse::HTTP_CREATED, ['Location' => sprintf('/api/entities/%s/%s', $type, $id)]);
    }
}
