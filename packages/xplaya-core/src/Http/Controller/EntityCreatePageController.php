<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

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
use Xplaya\Core\Access\Exception\PasswordRequiredException;
use Xplaya\Core\Access\Exception\RelationLockedException;
use Xplaya\Core\Access\Exception\FieldValueException;
use Xplaya\Core\Access\Exception\RequiredFieldMissingException;
use Twig\Markup as TwigMarkup;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\UserAdminAssignment;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\DetailLayout;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;
use Xplaya\Core\Http\EntityFormFields;
use Xplaya\Core\Http\FormDependencyRules;
use Xplaya\Core\Http\ParentLinkOptions;
use Xplaya\Core\Http\RecordLabel;
use Xplaya\Core\Security\Human\XplayaUser;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET/POST /entities/{type}/new - the human-facing twin of
 * CreateEntityController. Priority 10: without it,
 * this route and EntityDetailPageController's /entities/{type}/{id} both
 * match a "new" path segment (an {id} placeholder matches the literal
 * string "new" just as well as a real id), and which one wins would
 * depend on attribute-loading order rather than intent.
 *
 * DataAccess::create() is still the real enforcement for what actually
 * gets written (FieldNotAllowedException, AssignmentNotAllowedException,
 * TeamOutOfScopeException, AccessDeniedException all extend the same
 * AccessException, caught here as one group and shown back on the form) -
 * but the form itself only offers inputs for
 * DataAccess::creatableFieldNames(), so a field this actor may not set
 * never gets the chance to trip that exception in the first place.
 *
 * For type === 'User' only, this screen also sets an initial password and
 * team membership right after create() - see
 * EntityEditPageController::applyUserExtras()'s docblock for why neither
 * can go through DataAccess::create() itself (passwordHash is Internal,
 * User::supportsTeamScope is false) and why ROLE_ADMIN is required here
 * independently of this actor's row/field ACL on User.
 */
#[AsController]
final class EntityCreatePageController
{
    /** parentRelation value for a record hanging from a polymorphic parent. */
    private const LINK_PARENT = '@parent';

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
        private readonly UserAdminAssignment $adminAssignment,
    ) {
    }

    #[Route(path: '/entities/{type}/new', name: 'xplaya_entity_new', methods: ['GET', 'POST'], priority: 10)]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, Request $request): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $meta = $this->entities->get($type);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        // B037: presente solo cuando este alta se abrio desde el boton
        // "Nuevo {hijo}" del panel de registros relacionados de un padre -
        // ver el docblock de parentContext() para la validacion completa.
        // Se resuelve UNA sola vez, antes de distinguir GET/POST, porque
        // las tres ramas de abajo lo necesitan.
        $parentContext = $this->parentContext($request, $meta, $actor);
        // A record opened from the tasks section: its parent is the polymorphic pair, not a foreign key.
        $isLinkParent = $parentContext !== null && $parentContext['relation'] === self::LINK_PARENT;
        if ($parentContext !== null && !$isLinkParent) {
            // Una dependencia del padre puede dejar esta relación de solo
            // lectura según su estado: se rechaza de forma explícita.
            try {
                $this->dataAccess->assertRelationUnlocked($parentContext['type'], $parentContext['id'], $parentContext['relation'], $actor);
            } catch (RelationLockedException $e) {
                throw new AccessDeniedException($e->getMessage(), $e);
            }
        }
        $lockedFields = $parentContext !== null && !$isLinkParent ? [$parentContext['fkField']] : [];

        // Alta embebida desde el selector de un campo de registro foráneo
        // (botón "Crear nuevo" del modal): corre en un iframe, igual que el
        // alta de un hijo, pero al guardar devuelve el registro creado a la
        // página de arriba en vez de navegarla. Nunca se combina con el
        // contexto de padre.
        $picker = $parentContext === null && $request->query->getBoolean('picker');

        // Embedded in a modal (child record or "create new" from a record
        // picker) the form uses the compact detail layout.
        // A task needs its dates and status, so its modal keeps the full form.
        $formMeta = ($parentContext !== null && !$isLinkParent) || $picker
            ? $this->withDetailLayoutOverride($meta, $meta->smallDetailLayout)
            : $meta;

        // B041, pedido de Cristian: "layout/smallDetail... la que se
        // muestra en la vista de la entidad Padre en el modal para crear
        // o editar" - embebido (parentContext !== null) el formulario usa
        // el arbol COMPACTO ($meta->smallDetailLayout) en vez del completo
        // ($meta->detailLayout); fuera de un modal, sin ningun cambio. Ver
        // withDetailLayoutOverride() mas abajo - EntityFormFields::build()
        // y $formMeta->detailLayout->rows son los DOS puntos que leen esto,
        // asi que $formMeta (nunca $meta) es lo que se les pasa de aca en
        // adelante.

        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_create', (string) $request->request->get('_csrf_token')))) {
                throw new InvalidCsrfTokenException('Invalid CSRF token.');
            }

            $data = $this->payloadFromForm($request, $meta);

            // El campo bloqueado nunca se deja en manos de lo que haya
            // viajado en el input oculto - se pisa siempre con el id ya
            // validado por parentContext() (actor con Read confirmado
            // sobre ESE padre en particular), para que alguien editando el
            // POST a mano en las herramientas de desarrollador nunca pueda
            // asociar el alta a un padre distinto del que esta pantalla en
            // realidad mostro.
            if ($parentContext !== null) {
                $data[$parentContext['fkField']] = $parentContext['id'];
                if ($isLinkParent) {
                    $data['parentType'] = $parentContext['type'];
                }
            }

            try {
                if ($type === 'User'
                    && $request->request->has('_userExtrasPresent')
                    && (string) ($data['userType'] ?? 'regular') === 'regular'
                    && (string) $request->request->get('_password', '') === ''
                ) {
                    throw new PasswordRequiredException();
                }

                $id = $this->dataAccess->create($type, $data, $actor);

                // Ver EntityEditPageController::applyUserExtras() - misma
                // guardia, mismo sentinel _userExtrasPresent (solo lo manda
                // entity/new.html.twig si la sección se renderizó, lo que ya
                // exigió ROLE_ADMIN del lado del Twig).
                if ($type === 'User' && $request->request->has('_userExtrasPresent')) {
                    $userNotices = $this->applyUserExtras($id, (string) ($data['userType'] ?? 'regular'), (string) ($data['email'] ?? ''), $request);
                    foreach ($userNotices as $userNotice) {
                        $request->getSession()->getFlashBag()->add('success', $userNotice);
                    }
                }

                // B037: este alta corre DENTRO del iframe del modal "Nuevo
                // {hijo}" - un RedirectResponse normal navegaria el IFRAME
                // al detalle del hijo recien creado (con su propio
                // sidebar/topbar, adentro de la ventanita del modal). En
                // cambio, se devuelve una pagina chica que redirige la
                // ventana de ARRIBA al detalle del PADRE - el modal
                // desaparece solo porque la pagina que lo contenia dejo de
                // existir.
                if ($parentContext !== null) {
                    return new Response($this->twig->render('@XplayaCore/entity/_embedded_create_success.html.twig', [
                        'redirectUrl' => $this->router->generate($this->entities->get($parentContext['type'])->editableByDefault ? 'xplaya_entity_edit' : 'xplaya_entity_detail', ['type' => $parentContext['type'], 'id' => $parentContext['id']]),
                    ]));
                }

                if ($picker) {
                    $created = $this->dataAccess->find($type, $id, $actor);
                    $label = RecordLabel::of($meta, $created ?? [], $id);

                    return new Response($this->twig->render('@XplayaCore/entity/_embedded_picker_success.html.twig', [
                        'createdId' => $id,
                        'createdLabel' => $label,
                    ]));
                }

                // Una entidad que abre directo en edición vuelve a la edición tras guardar.
                return new RedirectResponse($this->router->generate(
                    $meta->editableByDefault ? 'xplaya_entity_edit' : 'xplaya_entity_detail',
                    ['type' => $type, 'id' => $id],
                ));
            } catch (AccessException $e) {
                $creatableFields = $this->dataAccess->creatableFieldNames($type, $actor);
                $relationLabelsForForm = $this->relationLabels($meta, $data, $actor);
                if ($parentContext !== null) {
                    $relationLabelsForForm[$parentContext['fkField']] = $parentContext['label'];
                }
                $fields = $this->formFields->build($formMeta, $data, $this->assignableUsers($meta, $actor), $relationLabelsForForm, $creatableFields, recordExists: false, enumSourceOptions: $this->enumSourceOptions($meta, $actor), lockedFields: $lockedFields, parentTypes: $this->parentTypes($meta, $data, $actor));

                $fields = $isLinkParent ? $this->withoutParentField($fields) : $fields;

                return new Response($this->twig->render('@XplayaCore/entity/new.html.twig', [
                    'type' => $type,
                    'fields' => $fields,
                    'fieldsByName' => array_column($fields, null, 'name'),
                    'layoutRows' => $formMeta->detailLayout->rows,
                    'dependencyRules' => FormDependencyRules::of($meta, \Xplaya\Core\Access\Meta\FieldDependency::STATE_NEW),
                    'error' => $e instanceof FieldValueException ? $e->messageFor($this->labels->field($e->entityType, $e->field)) : ($e instanceof RequiredFieldMissingException ? new TwigMarkup(RequiredFieldMissingException::htmlMessageFor($this->labels->field($e->entityType, $e->field)), 'UTF-8') : ($e instanceof ConditionalRequiredFieldException ? new TwigMarkup(ConditionalRequiredFieldException::htmlMessageFor($this->labels->field($e->entityType, $e->field), $this->labels->field($e->entityType, $e->controllerField), $e->operator, $this->dependencyValueLabels($meta, $e, $actor)), 'UTF-8') : $e->getMessage())),
                    'parentContext' => $parentContext,
                    'picker' => $picker,
                ]));
            }
        }

        $creatableFields = $this->dataAccess->creatableFieldNames($type, $actor);
        $defaultValues = $this->defaultValues($meta, $actor);
        // A default can be the id of a related record (a default expression
        // that looks one up): its text has to be resolved too, or the picker
        // shows the raw id.
        $relationLabelsForForm = $this->relationLabels($meta, $defaultValues, $actor);
        if ($parentContext !== null && !$isLinkParent) {
            $defaultValues[$parentContext['fkField']] = $parentContext['id'];
            $relationLabelsForForm[$parentContext['fkField']] = $parentContext['label'];
        }
        if ($isLinkParent) {
            $defaultValues += ['status' => 'not_started'];
        }
        $fields = $this->formFields->build($formMeta, $defaultValues, $this->assignableUsers($meta, $actor), $relationLabelsForForm, editableFields: $creatableFields, recordExists: false, enumSourceOptions: $this->enumSourceOptions($meta, $actor), lockedFields: $lockedFields, parentTypes: $this->parentTypes($meta, $defaultValues, $actor));

        $fields = $isLinkParent ? $this->withoutParentField($fields) : $fields;

        return new Response($this->twig->render('@XplayaCore/entity/new.html.twig', [
            'type' => $type,
            'fields' => $fields,
            'fieldsByName' => array_column($fields, null, 'name'),
            'layoutRows' => $formMeta->detailLayout->rows,
            'dependencyRules' => FormDependencyRules::of($meta, \Xplaya\Core\Access\Meta\FieldDependency::STATE_NEW),
            'error' => null,
            'parentContext' => $parentContext,
            'picker' => $picker,
        ]));
    }

    /**
     * Precarga, SOLO en el formulario de alta EN BLANCO (el re-render tras
     * un error unas líneas más arriba ya trae, en $data, lo que el actor
     * tipeó - nunca hay que pisarlo con el valor de fábrica), el valor de
     * negocio por defecto de todo campo que lo tenga configurado
     * (Admin\SchemaSynchronizer::setFieldRequired()'s $requiredDefault,
     * Access\Meta\FieldDefinition::$requiredDefault) - pedido explícito de
     * Cristian: "para todos los campos, al crear un registro precargar
     * campo con valor por defecto". Deliberadamente para CUALQUIER campo
     * que tenga uno guardado, no solo uno "Requerido" ahora mismo - $required
     * únicamente decide si guardar vacío se rechaza o se completa en
     * silencio (Access\RowMapper::resolveRequiredValue()), nunca si el
     * formulario debe mostrarlo de entrada.
     *
     * $currentValues cumple acá el mismo rol que ya cumple en el
     * re-render de error: EntityFormFields::build() no necesitó ningún
     * cambio para saber leer un valor de ahí.
     *
     * @return array<string, string>
     */
    private function defaultValues(EntityMeta $meta, UserContext $actor): array
    {
        $values = [];

        foreach ($meta->fields as $field) {
            if ($field->visibility === FieldVisibility::Standard && $field->requiredDefault !== null) {
                $values[$field->logicalName] = $field->requiredDefault;
            }
        }

        // Un usuario nuevo nace activo y de tipo Regular: de otro modo se
        // crearía inactivo y no podría iniciar sesión.
        if ($meta->name === 'User') {
            $values += ['userType' => 'regular', 'isActive' => '1'];
        }

        // Bug real reportado por Cristian: "en el listado IdMoneda de los
        // campos, en ninguno está cargando la moneda global". El selector
        // de moneda de un Campo tipo Moneda (B036) es un Lista con entidad
        // fuente 'Moneda' (B034) - NUNCA tiene $requiredDefault, así que el
        // bucle de arriba no lo toca. withBaseCurrencyFirst() (ver
        // enumSourceOptions() más abajo) solo reordena las OPCIONES del
        // <select>; _form_fields.html.twig antepone su propio
        // <option value="">—</option> de placeholder ANTES de esas
        // opciones, sin importar el orden - sin un valor explícito acá, ese
        // placeholder es lo que el navegador muestra seleccionado por
        // defecto, no la primera opción real.
        $baseCurrencyId = $this->systemSettings->getBaseCurrencyId();
        if ($baseCurrencyId !== null) {
            foreach ($meta->fields as $field) {
                if ($field->type === FieldType::Enum && $field->enumSourceEntity === 'Moneda') {
                    $values[$field->logicalName] = $baseCurrencyId;
                }
            }
        }

        // A field's default expression (for example "the open shift of the
        // person connected") wins over a fixed fallback: it is the more
        // specific instruction.
        return $this->dataAccess->evaluatedDefaults($meta->name, $actor) + $values;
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
                // An unchecked checkbox submits nothing at all - absence
                // means false here, there is no prior value to fall back to.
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
            // This actor's role has no reach into User at all (e.g. Sales
            // Representative, which has no role_permission row for it) -
            // EntityFormFields falls back to a plain text input for
            // assignedUserId when no options come back.
            return [];
        }

        return array_map(
            static fn (array $row): array => ['id' => (string) $row['id'], 'name' => (string) ($row['name'] ?? $row['id'])],
            $result->rows,
        );
    }

    /**
     * Pre-resolves, for every BelongsTo-backed FK field that already has a
     * value (only reachable here on the error-redisplay branch - a brand
     * new record has no current values yet), the target record's label
     * (its own first listFields entry), so EntityFormFields never touches
     * DataAccess itself (see EntityFormField's docblock). Skips
     * a value silently, same as assignableUsers() above, when the actor
     * cannot read the target record at all - the picker then just shows
     * the raw id instead of a resolved label.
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
     * (B041) Construye una EntityMeta nueva con $detailLayout reemplazado
     * por el árbol que se le pase - mismo patrón que ya usan los
     * reconstructores privados de Schema\CompositeEntityMetaProvider
     * (withDetailLayout(), etc.): EntityMeta es inmutable, así que
     * "cambiar" un campo siempre es construir una instancia nueva con todo
     * lo demás igual. Copia privada propia en vez de un método compartido,
     * mismo criterio de duplicación que ya rige entre este controlador y
     * EntityEditPageController (assignableUsers()/relationLabels()/
     * enumSourceOptions() están duplicados ahí también) - EntityEditPageController
     * tiene su propia copia idéntica.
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
     * B037: valida los tres parámetros de query opcionales que arma el
     * botón "Nuevo {hijo}" del panel de registros relacionados de un
     * padre (entity/detail.html.twig, EntityDetailPageController::
     * relatedSections()) - parentType/parentId/parentRelation. Null ante
     * CUALQUIER cosa que no cierre perfecto (alguno ausente, la relación
     * no existe, no es un HasMany sin junction que apunte a ESTE $type,
     * el hijo no tiene ninguna relación BelongsTo recíproca hacia el
     * padre, o el actor no puede leer esa fila puntual) - un alta común
     * no sabe nada de esto ni tiene por qué, así que se degrada a un alta
     * cualquiera en vez de tirar un error, mismo criterio "un pedido que
     * no cierra degrada, nunca revienta" que ya usa
     * DataAccess::searchLabel() para sus propios parámetros opcionales.
     *
     * Nunca confía en $parentId a ciegas para armar la etiqueta a
     * mostrar: el find() de más abajo es el mismo chequeo de ACL que
     * cualquier otra lectura en este motor - un actor sin Read sobre esa
     * fila puntual del padre (o un id que no existe) descarta TODO el
     * contexto, no solo la etiqueta. Este mismo resultado (ya validado)
     * es también lo que el `POST` de más arriba usa para pisar el campo
     * bloqueado en vez de confiar en lo que haya viajado en el input
     * oculto - ver el comentario en __invoke().
     *
     * @return ?array{type: string, id: string, relation: string, fkField: string, label: string}
     */
    private function parentContext(Request $request, EntityMeta $meta, UserContext $actor): ?array
    {
        $parentType = (string) $request->query->get('parentType', '');
        $parentId = (string) $request->query->get('parentId', '');
        $parentRelation = (string) $request->query->get('parentRelation', '');

        if ($parentType === '' || $parentId === '' || $parentRelation === '') {
            return null;
        }

        if (!$this->entities->has($parentType)) {
            return null;
        }

        if ($parentRelation === self::LINK_PARENT) {
            return $this->linkParentContext($parentType, $parentId, $meta, $actor);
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

    /** @return ?array{type: string, id: string, relation: string, fkField: string, label: string} */
    private function linkParentContext(string $parentType, string $parentId, EntityMeta $meta, UserContext $actor): ?array
    {
        if (!in_array('parent', ParentLinkOptions::relationNames($meta), true) || !ParentLinkOptions::accepts($parentType)) {
            return null;
        }

        try {
            $row = $this->dataAccess->find($parentType, $parentId, $actor);
        } catch (AccessException) {
            return null;
        }

        return $row === null ? null : [
            'type' => $parentType,
            'id' => $parentId,
            'relation' => self::LINK_PARENT,
            'fkField' => 'parentId',
            'label' => RecordLabel::of($this->entities->get($parentType), $row, $parentId),
        ];
    }

    /**
     * The parent is already decided, so the form does not offer it.
     *
     * @param array<int, \Xplaya\Core\Http\EntityFormField> $fields
     * @return array<int, \Xplaya\Core\Http\EntityFormField>
     */
    private function withoutParentField(array $fields): array
    {
        return array_values(array_filter($fields, static fn ($field): bool => !in_array($field->name, ['parentType', 'parentId'], true)));
    }

    /**
     * Mismo lookup que EntityRelationAttachController::reciprocalFkField()
     * (duplicado a propósito, mismo criterio que relationLabels()/
     * assignableUsers() de más arriba) - la versión del otro controlador
     * TIRA cuando no encuentra la relación recíproca, porque ahí la
     * relación ya se validó como attachable un paso antes; esta versión
     * en cambio DEGRADA (null) porque parentContext() de arriba prefiere
     * ignorar un contexto de padre que no cierra en vez de romper un alta
     * que, sin ese contexto, sería un alta común y corriente.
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
     * Opciones EN VIVO para todo campo Lista con entidad fuente
     * configurada (B034, FieldDefinition::$enumSourceEntity) - mismo
     * patrón que assignableUsers() de arriba, generalizado a cualquier
     * campo Lista en vez de solo assignedUserId: hasta 200 registros de
     * la entidad fuente, ordenados por su propio primer campo de listado
     * (mismo campo que relationLabels() ya usa para la etiqueta de un
     * BelongsTo), value=id / label=ese campo. Un actor sin Read sobre la
     * entidad fuente, o una entidad fuente sin ningún registro todavía,
     * deja ese campo sin ninguna opción - EntityFormFields cae al mismo
     * texto libre que un Enum con catálogo estático vacío.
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
     * Same as EntityEditPageController::applyUserExtras() - kept as its own
     * private copy rather than a shared service, matching how
     * assignableUsers()/relationLabels() above are already duplicated
     * between the two controllers. See that method's docblock for the full
     * reasoning (why password/equipos cannot go through DataAccess::create()
     * itself, and why ROLE_ADMIN is checked here independently of this
     * actor's row/field ACL on User).
     *
     * @return array<int, string>
     */
    private function applyUserExtras(string $userId, string $userType, string $email, Request $request): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedException('Solo un administrador puede fijar la contraseña o los equipos de un usuario.');
        }

        $notices = [];

        $password = (string) $request->request->get('_password', '');
        if ($password !== '') {
            if ($userType !== 'regular') {
                $notices[] = 'La contraseña no se aplicó: solo los usuarios de tipo "Regular" inician sesión con contraseña.';
            } else {
                $placeholder = new XplayaUser($userId, '', $email, null, []);
                $hash = $this->passwordHasher->hashPassword($placeholder, $password);
                $this->humanUsers->updatePasswordHash($userId, $hash);
                $notices[] = 'Contraseña asignada.';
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
}
