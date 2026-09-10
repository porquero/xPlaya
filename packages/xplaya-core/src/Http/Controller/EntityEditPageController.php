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
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Http\EntityFormFields;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET/POST /entities/{type}/{id}/edit - the human-facing twin of
 * UpdateEntityController. No path collision with
 * EntityDetailPageController here (unlike the /new route): "edit" is a
 * third path segment, so it never matches /entities/{type}/{id} at all
 * regardless of route registration order.
 *
 * The GET form is seeded from DataAccess::find(), which already applies
 * this actor's row-scoped field mask - a field they cannot read never
 * makes it into the form at all, the same as it never makes it into the
 * JSON payload. A field they CAN read but not EDIT no
 * longer shows a live input either - DataAccess::editableFieldNames()
 * (same row-scoped roles update() itself resolves) tells the form to
 * render it read-only instead, so it never gets submitted and never has
 * the chance to trip FieldNotAllowedException on save.
 *
 * This same change also fixed the report that motivated it: onlyActualChanges()
 * diffs the submission against the current row so that resubmitting a
 * value unchanged - which used to happen on EVERY save, because the
 * browser always sends every enabled field - is dropped before it ever
 * reaches DataAccess::update(), instead of being (incorrectly) treated as
 * an edit attempt. If NOTHING actually changed, update() is not called at
 * all and the form re-renders with a notice instead of a silent no-op
 * redirect - the visible confirmation that nothing needed saving is
 * deliberate, not a lesser version of a real save. Server-side
 * enforcement is untouched: DataAccess::update() still rejects a change
 * to a field this actor cannot edit exactly as before (AccessException,
 * caught below) - the form change only stops the accidental case where
 * the value never actually moved.
 */
#[AsController]
final class EntityEditPageController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
        private readonly EntityFormFields $formFields,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/edit', name: 'xplaya_entity_edit', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, string $id, Request $request): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $meta = $this->entities->get($type);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $currentRow = $this->dataAccess->find($type, $id, $actor);
        if ($currentRow === null) {
            throw new NotFoundHttpException(sprintf('%s#%s not found.', $type, $id));
        }

        $editableFields = $this->dataAccess->editableFieldNames($type, $id, $actor);

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_edit', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }

            $submitted = $this->payloadFromForm($request, $meta);
            $changes = $this->onlyActualChanges($submitted, $currentRow);

            if ($changes === []) {
                $fields = $this->formFields->build($meta, $currentRow, $this->assignableUsers($meta, $actor), $this->relationLabels($meta, $currentRow, $actor), $editableFields, recordExists: true);

                return new Response($this->twig->render('@XplayaCore/entity/edit.html.twig', [
                    'type' => $type,
                    'id' => $id,
                    'fields' => $fields,
                    'fieldsByName' => array_column($fields, null, 'name'),
                    'layoutRows' => $meta->detailLayout->rows,
                    'error' => null,
                    'notice' => 'No realizaste ninguna modificación.',
                ]));
            }

            try {
                $this->dataAccess->update($type, $id, $changes, $actor);

                return new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $type, 'id' => $id]));
            } catch (AccessException $e) {
                $mergedValues = [...$currentRow, ...$changes];
                $fields = $this->formFields->build($meta, $mergedValues, $this->assignableUsers($meta, $actor), $this->relationLabels($meta, $mergedValues, $actor), $editableFields, recordExists: true);

                return new Response($this->twig->render('@XplayaCore/entity/edit.html.twig', [
                    'type' => $type,
                    'id' => $id,
                    'fields' => $fields,
                    'fieldsByName' => array_column($fields, null, 'name'),
                    'layoutRows' => $meta->detailLayout->rows,
                    'error' => $e->getMessage(),
                    'notice' => null,
                ]));
            }
        }

        $fields = $this->formFields->build($meta, $currentRow, $this->assignableUsers($meta, $actor), $this->relationLabels($meta, $currentRow, $actor), $editableFields, recordExists: true);

        return new Response($this->twig->render('@XplayaCore/entity/edit.html.twig', [
            'type' => $type,
            'id' => $id,
            'fields' => $fields,
            'fieldsByName' => array_column($fields, null, 'name'),
            'layoutRows' => $meta->detailLayout->rows,
            'error' => null,
            'notice' => null,
        ]));
    }

    /**
     * Keeps only the submitted entries whose value actually differs from
     * $currentRow - a field the browser sent unchanged (which is
     * every enabled field, every time, regardless of what the user
     * touched) must not reach DataAccess::update() as if it were an edit.
     * A key absent from $currentRow (this actor cannot even read it, or it
     * is genuinely new) counts as changed rather than being silently
     * dropped - conservative by design, since update() is the real judge
     * of whether writing it is actually allowed.
     *
     * @param array<string, mixed> $submitted
     * @param array<string, mixed> $currentRow
     * @return array<string, mixed>
     */
    private function onlyActualChanges(array $submitted, array $currentRow): array
    {
        $changes = [];
        foreach ($submitted as $logicalName => $value) {
            if (!array_key_exists($logicalName, $currentRow) || $currentRow[$logicalName] !== $value) {
                $changes[$logicalName] = $value;
            }
        }

        return $changes;
    }

    /** @return array<string, mixed> */
    private function payloadFromForm(Request $request, EntityMeta $meta): array
    {
        $data = [];

        foreach ($meta->layout->detailFields as $logicalName) {
            $field = $meta->fieldByLogicalName($logicalName);
            if ($field === null || $field->visibility !== FieldVisibility::Standard) {
                continue;
            }

            if ($field->type === FieldType::Bool) {
                $data[$logicalName] = $request->request->has($logicalName);
                continue;
            }

            if (!$request->request->has($logicalName)) {
                // Absent on an edit means "leave unchanged" - the field
                // simply is not part of $changes, matching
                // DataAccess::update()'s own treatment of an absent key
                // (most visibly for 'teams', but the same reasoning
                // applies to any field the form did not submit).
                continue;
            }

            $raw = (string) $request->request->get($logicalName);
            $data[$logicalName] = match ($field->type) {
                FieldType::Int => $raw === '' ? null : (int) $raw,
                default => $raw === '' ? null : $raw,
            };
        }

        return $data;
    }

    /** @return array<int, array{id: string, name: string}> */
    private function assignableUsers(EntityMeta $meta, UserContext $actor): array
    {
        if ($meta->fieldByLogicalName('assignedUserId') === null || !$this->entities->has('User')) {
            return [];
        }

        try {
            $result = $this->dataAccess->list('User', new QueryCriteria(limit: 200, orderBy: ['name' => 'asc']), $actor);
        } catch (AccessException) {
            return [];
        }

        return array_map(
            static fn (array $row): array => ['id' => (string) $row['id'], 'name' => (string) ($row['name'] ?? $row['id'])],
            $result->rows,
        );
    }

    /**
     * Same as EntityCreatePageController::relationLabels() - kept as its
     * own private copy rather than a shared service, matching how
     * assignableUsers() above is already duplicated between the two
     * controllers.
     *
     * @param array<string, mixed> $currentValues
     * @return array<string, string>
     */
    private function relationLabels(EntityMeta $meta, array $currentValues, UserContext $actor): array
    {
        $labels = [];

        foreach ($meta->relations as $relation) {
            if ($relation->type !== RelationType::BelongsTo) {
                continue;
            }

            $fkField = $relation->name . 'Id';
            $value = $currentValues[$fkField] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            try {
                $targetRow = $this->dataAccess->find($relation->targetEntity, (string) $value, $actor);
            } catch (AccessException) {
                continue;
            }

            if ($targetRow === null) {
                continue;
            }

            $targetMeta = $this->entities->get($relation->targetEntity);
            $labelField = $targetMeta->layout->listFields[0] ?? null;
            $labels[$fkField] = $labelField !== null && isset($targetRow[$labelField])
                ? (string) $targetRow[$labelField]
                : (string) $value;
        }

        return $labels;
    }
}
