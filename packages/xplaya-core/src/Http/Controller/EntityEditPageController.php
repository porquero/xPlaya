<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Xplaya\Core\Http\NumberFields;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Exception\ConditionalRequiredFieldException;
use Xplaya\Core\Access\Exception\RelationLockedException;
use Xplaya\Core\Access\Exception\FieldValueException;
use Xplaya\Core\Access\Exception\RequiredFieldMissingException;
use Twig\Markup as TwigMarkup;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\UserAdminAssignment;
use Xplaya\Core\Http\PrintMenu;
use Xplaya\Core\Http\EntityFormField;
use Xplaya\Core\Http\RelatedBlocks;
use Xplaya\Core\Http\RelatedPathValues;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\DetailLayout;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\SystemRecords;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;
use Xplaya\Core\Http\ActivityFeed;
use Xplaya\Core\Http\EntityFormFields;
use Xplaya\Core\Http\FormDependencyRules;
use Xplaya\Core\Http\ParentLinkOptions;
use Xplaya\Core\Http\RecordLabel;
use Xplaya\Core\Security\Human\XplayaUser;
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
 *
 * For type === 'User' only, this same screen also carries two concerns
 * DataAccess::update() can never touch at all - password (passwordHash is
 * FieldVisibility::Internal, invisible to payloadFromForm()) and team
 * membership (User::supportsTeamScope is false, so a 'teams' payload is
 * refused outright; see HumanUserGatewayInterface::replaceUserTeams()'s
 * docblock for why that is a different table from entity_team). Both go
 * through applyUserExtras() below, gated on ROLE_ADMIN independently of
 * this actor's row/field ACL on User - that ACL is data
 * (role_permission_field seed rows), not a real guard against a non-admin
 * reaching a different gateway on a different table entirely.
 *
 * (B041) También sirve de destino para el modal "Editar" del panel de
 * registros relacionados de un padre (entity/detail.html.twig,
 * EntityDetailPageController::relatedSections()::canEditChild) - mismo
 * mecanismo de parentContext/iframe/window.top que
 * EntityCreatePageController ya tiene para "Nuevo {hijo}" (B037), ver
 * parentContext() más abajo para la validación completa (acá SÍ hay una
 * fila existente que verificar: que el hijo en efecto pertenezca a ESE
 * padre, no solo que la relación exista). Embebido, el formulario usa el
 * layout COMPACTO ($meta->smallDetailLayout, B041) en vez del completo.
 */
#[AsController]
final class EntityEditPageController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly Labels $labels,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
        private readonly EntityFormFields $formFields,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly HumanUserGatewayInterface $humanUsers,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly SystemSettingsAdministrator $systemSettings,
        private readonly RelatedBlocks $relatedBlocks,
        private readonly ActivityFeed $activityFeed,
        private readonly \Xplaya\Core\Http\RecordTasks $recordTasks,
        private readonly PrintMenu $printMenu,
        private readonly UserAdminAssignment $adminAssignment,
        private readonly RelatedPathValues $relatedValues,
    ) {
    }

    /**
     * Suma al formulario las celdas del layout que son un campo de un
     * registro relacionado: solo se muestran, con lo que quien edita puede
     * leer; las que no puede leer no aparecen.
     *
     * @param array<int, EntityFormField> $fields
     * @param array<string, mixed> $row
     * @return array<int, EntityFormField>
     */
    private function withPathFields(array $fields, EntityMeta $formMeta, array $row, UserContext $actor): array
    {
        return [...$fields, ...$this->relatedValues->formFields($formMeta, $row, $actor)];
    }

    /**
     * Relaciones del registro bajo el formulario: para cualquier entidad (con
     * los mismos permisos que el detalle) y nunca
     * dentro del modal embebido de un padre.
     *
     * @param array<string, mixed> $currentRow
     * @param array<string, mixed>|null $parentContext
     * @return list<array{kind: string, position: ?int, item: array<string, mixed>}>
     */
    private function relationBlocksFor(EntityMeta $meta, string $type, string $id, UserContext $actor, array $currentRow, ?array $parentContext): array
    {
        if ($parentContext !== null) {
            return [];
        }

        return $this->relatedBlocks->build($meta, $type, $id, $actor, $currentRow);
    }

    /**
     * Historial bajo la columna derecha: para cualquier entidad, igual que
     * en el detalle, y nunca dentro del modal embebido de un padre.
     *
     * @param array<string, mixed> $currentRow
     * @param array<string, mixed>|null $parentContext
     * @return ?array<string, mixed>
     */
    private function activityFor(EntityMeta $meta, string $type, string $id, UserContext $actor, array $currentRow, ?array $parentContext, Request $request): ?array
    {
        if ($parentContext !== null) {
            return null;
        }

        return $this->activityFeed->build($meta, $type, $id, $currentRow, $actor, $request->query->getInt('activity', ActivityFeed::PAGE_SIZE));
    }

    /**
     * "Eliminar" en la barra de una entidad editable por defecto: su listado
     * manda directo a esta pantalla, así que sin él no habría dónde borrar un
     * registro. Las demás entidades lo tienen en el detalle, y dentro del modal
     * embebido de un padre no se ofrece.
     *
     * @param array<string, mixed>|null $parentContext
     */
    private function canDeleteFromHere(EntityMeta $meta, string $type, string $id, UserContext $actor, ?array $parentContext): bool
    {
        return $meta->editableByDefault && $parentContext === null && $this->dataAccess->isDeletable($type, $id, $actor);
    }

    /**
     * "Imprimir" en la barra, con el mismo criterio que "Eliminar": solo en una
     * entidad editable por defecto y fuera del modal embebido.
     *
     * @param array<string, mixed>|null $parentContext
     * @return list<array{id: string, name: string}>
     */
    private function printTemplatesFromHere(EntityMeta $meta, string $type, UserContext $actor, ?array $parentContext): array
    {
        return $meta->editableByDefault && $parentContext === null ? $this->printMenu->templatesFor($type, $actor) : [];
    }

    #[Route(path: '/entities/{type}/{id}/edit', name: 'xplaya_entity_edit', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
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

        if ($this->dataAccess->isLocked($type, $id, $actor)) {
            // The detail page already shows the lock notice; a second error would repeat it.
            return new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $type, 'id' => $id]));
        }

        $editableFields = $this->dataAccess->editableFieldNames($type, $id, $actor);

        // B041: presente solo cuando esta edicion se abrio desde el boton
        // "Editar" del panel de registros relacionados de un padre - ver
        // el docblock de parentContext() para la validacion completa
        // (incluye que $currentRow en efecto pertenezca a ESE padre).
        $parentContext = $this->parentContext($request, $meta, $actor, $currentRow);
        $hasParent = $parentContext !== null && !($parentContext['embedded'] ?? false);
        if ($hasParent) {
            // Una dependencia del padre puede dejar esta relación de solo
            // lectura según su estado: se rechaza de forma explícita.
            try {
                $this->dataAccess->assertRelationUnlocked($parentContext['type'], $parentContext['id'], $parentContext['relation'], $actor);
            } catch (RelationLockedException $e) {
                throw new AccessDeniedException($e->getMessage(), $e);
            }
        }
        $lockedFields = $hasParent ? [$parentContext['fkField']] : [];
        $formMeta = $hasParent
            ? $this->withDetailLayoutOverride($meta, $meta->smallDetailLayout)
            : $meta;

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_edit', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }

            $submitted = $this->payloadFromForm($request, $meta);

            // Mismo criterio de seguridad que EntityCreatePageController::
            // __invoke() para el campo bloqueado: nunca se deja en manos de
            // lo que haya viajado en el POST (el campo ni siquiera se
            // renderiza en el layout compacto, pero un POST armado a mano
            // en las herramientas de desarrollador igual podria traerlo) -
            // se pisa siempre con el id ya validado por parentContext()
            // (que a su vez ya confirmo que $currentRow[$fkField] es
            // exactamente este mismo valor), asi que onlyActualChanges()
            // de mas abajo nunca lo cuenta como un cambio real.
            if ($hasParent) {
                $submitted[$parentContext['fkField']] = $parentContext['id'];
            }

            $changes = $this->onlyActualChanges($submitted, $currentRow);

            // Password/equipos son ajenos al diff de arriba - viven en otra
            // tabla, bajo otro gateway, y "sin cambios" en los campos
            // Standard de siempre no debe impedir aplicarlos. El sentinel
            // _userExtrasPresent (ver entity/edit.html.twig) solo está en el
            // POST si la sección se llegó a renderizar (lo que ya exigió
            // ROLE_ADMIN en el propio Twig) - aun así, applyUserExtras()
            // vuelve a exigirlo del lado del servidor, la única guardia real.
            $userNotices = [];
            if ($type === 'User' && $request->request->has('_userExtrasPresent')) {
                $teamsBefore = array_map('strval', array_column($this->userTeams($id, $actor), 'id'));
                $rolesBefore = array_map('strval', $this->humanUsers->findRoleIds($id));

                $userNotices = $this->applyUserExtras($id, (string) ($currentRow['userType'] ?? ''), (string) ($currentRow['email'] ?? ''), $request);

                // Cambiar solo equipos o roles también es un cambio real: sin
                // este aviso la pantalla diría que no se modificó nada.
                $sorted = static function (array $ids): array {
                    $ids = array_values(array_unique(array_map('strval', $ids)));
                    sort($ids);

                    return $ids;
                };
                if ($sorted($teamsBefore) !== $sorted($request->request->all('_teamIds')) || $sorted($rolesBefore) !== $sorted($request->request->all('_roleIds'))) {
                    $userNotices[] = 'Equipos y roles actualizados.';
                }
            }

            // _gridsSaved: la grilla de registros hijos ya se guardó desde esta misma
            // pantalla, así que aunque el padre no cambie no es "sin modificaciones".
            if ($changes === [] && $userNotices === [] && !$request->request->has('_gridsSaved')) {
                $fields = $this->withPathFields($this->formFields->build($formMeta, $currentRow, $this->assignableUsers($meta, $actor), $this->relationLabels($meta, $currentRow, $actor), $editableFields, recordExists: true, enumSourceOptions: $this->enumSourceOptions($meta, $actor), lockedFields: $lockedFields, parentTypes: $this->parentTypes($meta, $currentRow, $actor)), $formMeta, $currentRow, $actor);

                return new Response($this->twig->render('@XplayaCore/entity/edit.html.twig', [
                    'type' => $type,
                    'id' => $id,
                    'fields' => $fields,
                    'fieldsByName' => array_column($fields, null, 'name'),
                    'layoutRows' => $formMeta->detailLayout->rows,
                    'dependencyRules' => FormDependencyRules::of($meta),
                    'userTeams' => $type === 'User' ? $this->userTeams($id, $actor) : [],
                    'userRoles' => $type === 'User' ? $this->userRoles($id, $actor) : [],
                    'userIsAdmin' => $type === 'User' && $this->humanUsers->isAdmin($id),
                    'error' => null,
                    'notice' => 'No realizaste ninguna modificación.',
                    'parentContext' => $parentContext,
                    'editableByDefault' => $meta->editableByDefault,
                    'neighbours' => $this->dataAccess->neighbours($type, $id, $actor),
                    'recordLabel' => RecordLabel::of($meta, $currentRow, $id),
                    'relationBlocks' => $this->relationBlocksFor($meta, $type, $id, $actor, $currentRow, $parentContext),
            'activity' => $this->activityFor($meta, $type, $id, $actor, $currentRow, $parentContext, $request),
            'tasks' => $parentContext === null ? $this->recordTasks->build($type, $id, $actor) : null,
            'canDelete' => $this->canDeleteFromHere($meta, $type, $id, $actor, $parentContext),
            'printTemplates' => $this->printTemplatesFromHere($meta, $type, $actor, $parentContext),
                ]));
            }

            if ($changes !== []) {
                try {
                    $this->dataAccess->update($type, $id, $changes, $actor);
                } catch (AccessException $e) {
                    $mergedValues = [...$currentRow, ...$changes];
                    $fields = $this->withPathFields($this->formFields->build($formMeta, $mergedValues, $this->assignableUsers($meta, $actor), $this->relationLabels($meta, $mergedValues, $actor), $editableFields, recordExists: true, enumSourceOptions: $this->enumSourceOptions($meta, $actor), lockedFields: $lockedFields, parentTypes: $this->parentTypes($meta, $mergedValues, $actor)), $formMeta, $mergedValues, $actor);

                    return new Response($this->twig->render('@XplayaCore/entity/edit.html.twig', [
                        'type' => $type,
                        'id' => $id,
                        'fields' => $fields,
                        'fieldsByName' => array_column($fields, null, 'name'),
                        'layoutRows' => $formMeta->detailLayout->rows,
                        'dependencyRules' => FormDependencyRules::of($meta),
                        'userTeams' => $type === 'User' ? $this->userTeams($id, $actor) : [],
                        'userRoles' => $type === 'User' ? $this->userRoles($id, $actor) : [],
                        'userIsAdmin' => $type === 'User' && $this->humanUsers->isAdmin($id),
                        'error' => $e instanceof FieldValueException ? $e->messageFor($this->labels->field($e->entityType, $e->field)) : ($e instanceof RequiredFieldMissingException ? new TwigMarkup(RequiredFieldMissingException::htmlMessageFor($this->labels->field($e->entityType, $e->field)), 'UTF-8') : ($e instanceof ConditionalRequiredFieldException ? new TwigMarkup(ConditionalRequiredFieldException::htmlMessageFor($this->labels->field($e->entityType, $e->field), $this->labels->field($e->entityType, $e->controllerField), $e->operator, $this->dependencyValueLabels($meta, $e, $actor)), 'UTF-8') : $e->getMessage())),
                        'notice' => null,
                        'parentContext' => $parentContext,
                        'editableByDefault' => $meta->editableByDefault,
                        'neighbours' => $this->dataAccess->neighbours($type, $id, $actor),
                        'recordLabel' => RecordLabel::of($meta, $currentRow, $id),
                        'relationBlocks' => $this->relationBlocksFor($meta, $type, $id, $actor, $currentRow, $parentContext),
            'activity' => $this->activityFor($meta, $type, $id, $actor, $currentRow, $parentContext, $request),
            'tasks' => $parentContext === null ? $this->recordTasks->build($type, $id, $actor) : null,
            'canDelete' => $this->canDeleteFromHere($meta, $type, $id, $actor, $parentContext),
            'printTemplates' => $this->printTemplatesFromHere($meta, $type, $actor, $parentContext),
                    ]));
                }
            }

            foreach ($userNotices as $userNotice) {
                $request->getSession()->getFlashBag()->add('success', $userNotice);
            }

            // B041: mismo motivo que EntityCreatePageController::__invoke()
            // para "Nuevo {hijo}" (B037) - esta edicion corre DENTRO del
            // iframe del modal "Editar" de entity/detail.html.twig, asi
            // que un RedirectResponse normal navegaria el IFRAME al
            // detalle del hijo en vez de cerrar el modal. En cambio, se
            // devuelve una pagina chica que redirige la ventana de ARRIBA
            // al detalle del PADRE.
            if ($parentContext !== null) {
                return new Response($this->twig->render('@XplayaCore/entity/_embedded_edit_success.html.twig', [
                    'redirectUrl' => !$hasParent ? null : $this->router->generate($this->entities->get($parentContext['type'])->editableByDefault ? 'xplaya_entity_edit' : 'xplaya_entity_detail', ['type' => $parentContext['type'], 'id' => $parentContext['id']]),
                ]));
            }

            // Una entidad que abre directo en edición vuelve a la edición tras guardar.
            return new RedirectResponse($this->router->generate(
                $meta->editableByDefault ? 'xplaya_entity_edit' : 'xplaya_entity_detail',
                ['type' => $type, 'id' => $id],
            ));
        }

        $fields = $this->withPathFields($this->formFields->build($formMeta, $currentRow, $this->assignableUsers($meta, $actor), $this->relationLabels($meta, $currentRow, $actor), $editableFields, recordExists: true, enumSourceOptions: $this->enumSourceOptions($meta, $actor), lockedFields: $lockedFields, parentTypes: $this->parentTypes($meta, $currentRow, $actor)), $formMeta, $currentRow, $actor);

        return new Response($this->twig->render('@XplayaCore/entity/edit.html.twig', [
            'type' => $type,
            'id' => $id,
            'fields' => $fields,
            'fieldsByName' => array_column($fields, null, 'name'),
            'layoutRows' => $formMeta->detailLayout->rows,
            'dependencyRules' => FormDependencyRules::of($meta),
            'userTeams' => $type === 'User' ? $this->userTeams($id, $actor) : [],
            'userRoles' => $type === 'User' ? $this->userRoles($id, $actor) : [],
            'userIsAdmin' => $type === 'User' && $this->humanUsers->isAdmin($id),
            'error' => null,
            'notice' => null,
            'parentContext' => $parentContext,
            'editableByDefault' => $meta->editableByDefault,
            'neighbours' => $this->dataAccess->neighbours($type, $id, $actor),
            'recordLabel' => RecordLabel::of($meta, $currentRow, $id),
            'relationBlocks' => $this->relationBlocksFor($meta, $type, $id, $actor, $currentRow, $parentContext),
            'activity' => $this->activityFor($meta, $type, $id, $actor, $currentRow, $parentContext, $request),
            'tasks' => $parentContext === null ? $this->recordTasks->build($type, $id, $actor) : null,
            'canDelete' => $this->canDeleteFromHere($meta, $type, $id, $actor, $parentContext),
            'printTemplates' => $this->printTemplatesFromHere($meta, $type, $actor, $parentContext),
        ]));
    }

    /**
     * Contraseña y equipos de un User - ver el docblock de la clase.
     * Ninguno de los dos pasa por DataAccess::update() ni por su ACL de
     * fila/campo: es HumanUserGatewayInterface directo, la misma ruta que
     * xplaya:user:set-password ya usa para contraseña, más el método nuevo
     * replaceUserTeams() para equipos - por eso ROLE_ADMIN se exige acá
     * mismo, explícito, en vez de confiar en el role_permission_field de
     * turno para User (eso es dato de seed, no una guardia real sobre esta
     * ruta de escritura distinta).
     *
     * Equipos se reemplaza siempre por la lista completa que trajo el
     * formulario (los chips ya muestran la membresía actual al cargar, así
     * que enviar el form siempre significa "esta es la lista entera ahora")
     * - mismo contrato todo-o-nada que EntityTeamsController usa para
     * entity_team, aplicado acá a user_team.
     *
     * @return array<int, string> avisos para mostrar - nunca lanza por un
     *     rechazo esperado (contraseña enviada para un usuario 'service'),
     *     solo por algo genuinamente indebido (un no-admin llegando hasta acá)
     */
    private function applyUserExtras(string $userId, string $userType, string $email, Request $request): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedException('Solo un administrador puede cambiar la contraseña o los equipos de un usuario.');
        }

        // The Sistema user and role are off limits from every screen (see SystemRecords).
        $roleIdsSubmitted = array_map('strval', $request->request->all('_roleIds'));
        if (SystemRecords::isProtected('User', $userId) || in_array(SystemRecords::ROLE_ID, $roleIdsSubmitted, true)) {
            throw new AccessDeniedException('El usuario y el rol "Sistema" no se pueden modificar ni asignar.');
        }

        $notices = [];

        $password = (string) $request->request->get('_password', '');
        if ($password !== '') {
            if ($userType !== 'regular') {
                $notices[] = 'La contraseña no se aplicó: solo los usuarios de tipo "Regular" inician sesión con contraseña.';
            } else {
                // hashPassword() solo lee la CLASE de este objeto para saber
                // qué algoritmo le corresponde según security.yaml - nunca
                // lee getPassword() sobre esta instancia descartable, mismo
                // patrón que SetHumanPasswordCommand ya usa.
                $placeholder = new XplayaUser($userId, '', $email, null, []);
                $hash = $this->passwordHasher->hashPassword($placeholder, $password);
                $this->humanUsers->updatePasswordHash($userId, $hash);
                $notices[] = 'Contraseña actualizada.';
            }
        }

        $teamIds = array_values(array_unique(array_map('strval', $request->request->all('_teamIds'))));
        $this->humanUsers->replaceUserTeams($userId, $teamIds);

        $roleIds = array_values(array_unique(array_map('strval', $request->request->all('_roleIds'))));
        $this->humanUsers->replaceUserRoles($userId, $roleIds);

        // The administrator flag travels as a hidden 0 plus a checkbox 1.
        if ($request->request->has('_isAdmin')) {
            $actorId = $this->userContexts->fromToken($this->tokenStorage->getToken())->userId;
            $adminNotice = $this->adminAssignment->apply($userId, $userType, (string) $request->request->get('_isAdmin') === '1', $actorId);
            if ($adminNotice !== null) {
                $notices[] = $adminNotice;
            }
        }

        return $notices;
    }

    /**
     * Equipos actuales de un usuario, para precargar los chips removibles
     * del bloque "Usuario" del formulario - misma relación 'teams' ManyToMany
     * que UserDefinition ya declara (viaTable: 'user_team'), leída por el
     * camino genérico DataAccess::relate()/relateViaJunction() de siempre;
     * solo la ESCRITURA de esta relación no tiene camino genérico (ver
     * applyUserExtras() arriba).
     *
     * @return array<int, array{id: string, label: string}>
     */
    private function userTeams(string $userId, UserContext $actor): array
    {
        if (!$this->entities->has('Team')) {
            return [];
        }

        try {
            $result = $this->dataAccess->relate('User', $userId, 'teams', new QueryCriteria(limit: 50), $actor);
        } catch (AccessException|\InvalidArgumentException) {
            return [];
        }

        return array_map(
            static fn (array $team): array => ['id' => (string) $team['id'], 'label' => (string) ($team['name'] ?? $team['id'])],
            $result->rows,
        );
    }

    /**
     * Mismo mecanismo que userTeams() de arriba, para la relacion 'roles'
     * (viaTable: 'user_role') que UserDefinition tambien declara - misma
     * lectura generica DataAccess::relate()/relateViaJunction(), solo la
     * ESCRITURA tiene su propio camino (HumanUserGatewayInterface::
     * replaceUserRoles(), ver applyUserExtras() de arriba).
     *
     * @return array<int, array{id: string, label: string}>
     */
    private function userRoles(string $userId, UserContext $actor): array
    {
        if (!$this->entities->has('Role')) {
            return [];
        }

        try {
            $result = $this->dataAccess->relate('User', $userId, 'roles', new QueryCriteria(limit: 50), $actor);
        } catch (AccessException|\InvalidArgumentException) {
            return [];
        }

        return array_map(
            static fn (array $role): array => ['id' => (string) $role['id'], 'label' => (string) ($role['name'] ?? $role['id'])],
            $result->rows,
        );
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
            $current = $currentRow[$logicalName] ?? null;
            // The form shows a decimal without its padding zeros.
            $same = $current === $value
                || (is_string($current) && is_string($value) && str_contains($current, '.') && is_numeric($value) && NumberFields::plain($current) === NumberFields::plain($value));
            if (!array_key_exists($logicalName, $currentRow) || !$same) {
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

            if ($field->type === FieldType::Matrix) {
                // The row editor always sends this marker, so "every row
                // removed" (nothing else posted) is told apart from "field
                // not on the form".
                if ($request->request->has($logicalName . '__present')) {
                    $data[$logicalName] = array_values(array_filter($request->request->all($logicalName), 'is_array'));
                }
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
                FieldType::Int => $raw === '' ? null : (preg_match('/^\s*-?\d+\s*$/', $raw) === 1 ? (int) $raw : $raw),
                // B045: un <input type="month"> (precision "Solo mes y
                // ano", Access\Meta\DatePrecision::MonthYear) manda
                // 'YYYY-MM' - la columna sigue siendo DATE, asi que
                // necesita un dia. "01" siempre, nunca el ultimo dia del
                // mes ni nada mas elaborado - un valor fijo y predecible,
                // consistente con lo que Http\EntityFormFields::build()
                // ya recorta de vuelta al mostrarlo.
                FieldType::Date => $raw === '' ? null : ($field->datePrecision === DatePrecision::MonthYear && preg_match('/^\d{4}-\d{2}$/', $raw) === 1 ? $raw . '-01' : $raw),
                default => $raw === '' ? null : $raw,
            };
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<int, array{value: string, label: string}>
     */
    private function parentTypes(EntityMeta $meta, array $values, UserContext $actor): array
    {
        return ParentLinkOptions::types($meta, $values, $this->entities, $this->dataAccess, $this->labels, $actor);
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
        $labels = ParentLinkOptions::labels($meta, $currentValues, $this->entities, $this->dataAccess, $actor);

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
            $labels[$fkField] = RecordLabel::of($targetMeta, $targetRow, (string) $value);
        }

        return $labels;
    }

    /**
     * Valores de la condición de una dependencia incumplida, con el texto
     * que ve la persona (Sí/No, etiqueta de la opción o del registro).
     *
     * @return array<int, string>
     */
    private function dependencyValueLabels(EntityMeta $meta, ConditionalRequiredFieldException $e, UserContext $actor): array
    {
        return FormDependencyRules::valueLabels($meta, $e->controllerField, $e->values, function (string $entity, string $id) use ($actor): ?string {
            try {
                $row = $this->dataAccess->find($entity, $id, $actor);
                if ($row === null || !$this->entities->has($entity)) {
                    return null;
                }

                return RecordLabel::of($this->entities->get($entity), $row, $id);
            } catch (AccessException) {
                return null;
            }
        });
    }

    /**
     * Same as EntityCreatePageController::enumSourceOptions() (B034) - kept
     * as its own private copy rather than a shared service, matching how
     * assignableUsers()/relationLabels() above are already duplicated
     * between the two controllers.
     *
     * @return array<string, array<int, array{value: string, label: string}>>
     */
    private function enumSourceOptions(EntityMeta $meta, UserContext $actor): array
    {
        $options = [];

        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::Enum || $field->enumSourceEntity === null) {
                continue;
            }

            if (!$this->entities->has($field->enumSourceEntity)) {
                continue;
            }

            $targetMeta = $this->entities->get($field->enumSourceEntity);
            $labelField = $targetMeta->layout->listFields[0] ?? 'id';

            try {
                $result = $this->dataAccess->list($field->enumSourceEntity, new QueryCriteria(limit: 200, orderBy: [$labelField => 'asc']), $actor);
            } catch (AccessException) {
                continue;
            }

            $options[$field->logicalName] = array_map(
                static fn (array $row): array => ['value' => (string) $row['id'], 'label' => RecordLabel::of($targetMeta, $row, (string) $row['id'])],
                $result->rows,
            );

            if ($field->enumSourceEntity === 'Moneda') {
                $options[$field->logicalName] = $this->withBaseCurrencyFirst($options[$field->logicalName]);
            }
        }

        return $options;
    }

    /**
     * B036 (ajuste, pedido de Cristian: "la lista para tipo de moneda
     * siempre debe iniciar con la moneda base del sistema"): mueve la
     * moneda base configurada en "Configuración general"
     * (Admin\SystemSettingsAdministrator::getBaseCurrencyId()) al
     * principio de las opciones de un campo Lista con entidad fuente
     * 'Moneda' (B034) - el orden alfabético normal (hoy por "codigo", el
     * campo etiqueta configurado para Moneda) sigue rigiendo para el
     * resto, esto solo reubica UNA fila.
     * Nunca cambia qué id termina seleccionado, solo el orden en que se
     * listan. Sin moneda base configurada todavía (null), o si esa moneda
     * no aparece entre las opciones (por ejemplo, un actor sin Read sobre
     * ella), la lista queda exactamente como venía.
     *
     * @param array<int, array{value: string, label: string}> $options
     * @return array<int, array{value: string, label: string}>
     */
    private function withBaseCurrencyFirst(array $options): array
    {
        $baseCurrencyId = $this->systemSettings->getBaseCurrencyId();
        if ($baseCurrencyId === null) {
            return $options;
        }

        $baseIndex = null;
        foreach ($options as $index => $option) {
            if ($option['value'] === $baseCurrencyId) {
                $baseIndex = $index;
                break;
            }
        }

        if ($baseIndex === null || $baseIndex === 0) {
            return $options;
        }

        $base = $options[$baseIndex];
        unset($options[$baseIndex]);

        return array_merge([$base], array_values($options));
    }

    /**
     * (B041) Misma copia privada que EntityCreatePageController::
     * withDetailLayoutOverride() - ver ese docblock.
     */
    private function withDetailLayoutOverride(EntityMeta $meta, DetailLayout $override): EntityMeta
    {
        return new EntityMeta(
            $meta->name,
            $meta->table,
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
            $meta->fields,
            $meta->relations,
            $meta->layout,
            $meta->formula,
            $override,
            searchFields: $meta->searchFields,
            smallDetailLayout: $meta->smallDetailLayout,
            editableByDefault: $meta->editableByDefault,
            recordsHistory: $meta->recordsHistory,
            fieldDependencies: $meta->fieldDependencies,
        );
    }

    /**
     * (B041) Misma validación que EntityCreatePageController::
     * parentContext() (mismos tres parámetros de query, misma exigencia de
     * relación HasMany-sin-junction con FK recíproca, mismo "un pedido que
     * no cierra degrada, nunca revienta") MÁS una verificación extra que
     * el alta no necesita: acá el hijo YA existe, así que se confirma que
     * $currentRow[$fkField] sea exactamente $parentId antes de aceptar el
     * contexto - sin esto, una URL con un parentId ajeno (copiada a mano, o
     * el iframe de otro hijo abierto por error) dejaría "locked" un campo
     * que en realidad ya apunta a un padre distinto, y el forzado de
     * __invoke() lo reasignaría al padre equivocado en el próximo guardado.
     *
     * @param array<string, mixed> $currentRow
     * @return ?array{type: string, id: string, relation: string, fkField: string, label: string}
     */
    private function parentContext(Request $request, EntityMeta $meta, UserContext $actor, array $currentRow): ?array
    {
        $parentType = (string) $request->query->get('parentType', '');
        $parentId = (string) $request->query->get('parentId', '');
        $parentRelation = (string) $request->query->get('parentRelation', '');

        // Edited from a modal in the list: blank layout, no parent record.
        if ($parentType === '' && $request->query->getBoolean('embedded')) {
            return ['embedded' => true, 'type' => '', 'id' => '', 'relation' => '', 'fkField' => '', 'label' => ''];
        }

        if ($parentType === '' || $parentId === '' || $parentRelation === '') {
            return null;
        }

        if (!$this->entities->has($parentType)) {
            return null;
        }

        $parentMeta = $this->entities->get($parentType);
        $relation = $parentMeta->relation($parentRelation);
        $isForeignKeyHasMany = $relation !== null
            && $relation->type === RelationType::HasMany
            && $relation->viaTable === null
            && $relation->targetEntity === $meta->name;

        if (!$isForeignKeyHasMany) {
            return null;
        }

        $fkField = $this->reciprocalFkField($meta, $parentType);
        if ($fkField === null) {
            return null;
        }

        if ((string) ($currentRow[$fkField] ?? '') !== $parentId) {
            return null;
        }

        try {
            $parentRow = $this->dataAccess->find($parentType, $parentId, $actor);
        } catch (AccessException) {
            return null;
        }

        if ($parentRow === null) {
            return null;
        }

        $label = RecordLabel::of($parentMeta, $parentRow, $parentId);

        return [
            'type' => $parentType,
            'id' => $parentId,
            'relation' => $parentRelation,
            'fkField' => $fkField,
            'label' => $label,
        ];
    }

    /**
     * Misma copia privada que EntityCreatePageController::reciprocalFkField()
     * - ver ese docblock.
     */
    private function reciprocalFkField(EntityMeta $targetMeta, string $sourceEntityType): ?string
    {
        foreach ($targetMeta->relations as $candidate) {
            if ($candidate->type === RelationType::BelongsTo && $candidate->targetEntity === $sourceEntityType) {
                return $candidate->name . 'Id';
            }
        }

        return null;
    }
}
