<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Dashboard\ReportPlacement;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\DateDisplayFormat;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\DependencyEffect;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\EnumColor;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\LinkTemplate;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Meta\TimeDisplayFormat;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\SystemRecords;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;
use Xplaya\Core\Access\FieldDependencyEvaluator;
use Xplaya\Core\Http\ActivityFeed;
use Xplaya\Core\Http\PrintMenu;
use Xplaya\Core\Http\FormDependencyRules;
use Xplaya\Core\Http\CurrencySymbols;
use Xplaya\Core\Http\NumberFields;
use Xplaya\Core\Http\RecordLabel;
use Xplaya\Core\Http\RelatedBlocks;
use Xplaya\Core\Http\RelatedPathValues;
use Xplaya\Core\Http\RecordLockAccess;
use Xplaya\Core\Http\ReportStrips;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type}/{id} - the human-facing twin of FindEntityController.
 * Same non-distinction DataAccess itself makes: a row
 * that does not exist and one that exists but is out of this actor's reach
 * both 404 here, revealing nothing about which case it was.
 *
 * Also gathers the "related records" table for every HasMany relation with
 * no junction table, and, since B004, every admin-declared ManyToMany
 * relation (RelationDefinition::$isManaged) - a hardcoded ManyToMany like
 * Task.teams or User.roles is deliberately left out, since it already has
 * its own dedicated UI elsewhere (see that property's docblock).
 */
#[AsController]
final class EntityDetailPageController
{
    private const RELATED_LIMIT = 50;

    /** @var array<string, string> entidad + id => etiqueta, dentro de un mismo request */
    private array $relatedCellLabels = [];

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly \Xplaya\Core\Access\GlobalPermissionResolver $globalPermissions,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
        private readonly SystemSettingsAdministrator $systemSettings,
        private readonly FieldDependencyEvaluator $dependencyEvaluator,
        private readonly RelatedBlocks $relatedBlocks,
        private readonly ActivityFeed $activityFeed,
        private readonly PrintMenu $printMenu,
        private readonly RecordLockAccess $lockAccess,
        private readonly ReportStrips $reportStrips,
        private readonly CurrencySymbols $currencySymbols,
        private readonly RelatedPathValues $relatedValues,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}', name: 'xplaya_entity_detail', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, string $id, #[MapQueryParameter] int $activity = ActivityFeed::PAGE_SIZE): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $meta = $this->entities->get($type);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $row = $this->dataAccess->find($type, $id, $actor);
        if ($row === null) {
            throw new NotFoundHttpException(sprintf('%s#%s not found.', $type, $id));
        }

        // B003: "Editar"/"Eliminar" ya no se muestran siempre - antes el
        // actor recien se enteraba de que no tenia el permiso al enviar.
        // $editableFields se calcula UNA sola vez acá y se pasa a
        // auditInfo() (que ya lo necesitaba para canEditAssignment) en vez
        // de que ese metodo repita la misma llamada a DataAccess.
        $editableFields = $this->dataAccess->editableFieldNames($type, $id, $actor);
        $parentLinks = $this->parentLinks($meta, $row, $actor);

        $locked = $this->dataAccess->isLocked($type, $id, $actor);

        return new Response($this->twig->render('@XplayaCore/entity/detail.html.twig', [
            'type' => $type,
            'id' => $id,
            'reportStrips' => $this->reportStrips->for($type, ReportPlacement::ABOVE_DETAIL, $id),
            'sideReports' => $this->reportStrips->for($type, ReportPlacement::RIGHT_OF_DETAIL, $id),
            'reportCells' => $this->reportStrips->cells($meta, $id),
            'layoutRows' => $meta->detailLayout->rows,
            // Las celdas que son un campo de un registro relacionado se
            // resuelven con el actor que mira y se leen como cualquier campo.
            'row' => $this->relatedValues->withValues($meta, [$row], $this->relatedValues->layoutPaths($meta->detailLayout), $actor)[0],
            'pathLabels' => $this->relatedValues->labelsFor($meta, $this->relatedValues->layoutPaths($meta->detailLayout)),
            'recordLabel' => RecordLabel::of($meta, $row, $id),
            'neighbours' => $this->dataAccess->neighbours($type, $id, $actor),
            // Un registro bloqueado no se edita ni se borra: los botones se
            // ocultan y la pantalla lo avisa (el motor lo rechaza igual).
            'locked' => $locked,
            'canLock' => $this->lockAccess->canLock(),
            'canEdit' => $editableFields !== [] && !$locked,
            'canDelete' => !$locked && $this->dataAccess->isDeletable($type, $id, $actor),
            'printTemplates' => $this->printMenu->templatesFor($type, $actor),
            'audit' => array_merge(
                $this->auditInfo($meta, $type, $id, $row, $actor, $editableFields),
                $locked ? ['canEditAssignment' => false, 'canEditTeams' => false] : [],
            ),
            'userMemberships' => $type === 'User' ? $this->userMemberships($id, $actor) : null,
            'fieldFormats' => $this->fieldFormats($meta),
            'matrixColumns' => $this->matrixColumns($meta),
            'enumLabels' => $this->enumLabels($meta) + $this->enumSourceLabels($meta, $row, $actor),
            'enumColors' => $this->enumColors($meta),
            'numberFields' => NumberFields::of($meta),
            'currencySymbols' => $this->currencySymbols->forRow($meta, $row, $actor),
            'currencyFields' => NumberFields::currencyFieldOf($meta),
            'relationLabels' => $this->relationLabels($meta, $row, $actor),
            'fileFields' => $this->fileFieldNames($meta),
            'relationTargets' => $this->relationTargets($meta),
            'parentLinks' => $parentLinks,
            'relationBlocks' => $this->relatedBlocks->build($meta, $type, $id, $actor, $row),
            'dateDisplayValues' => $this->dateDisplayValues($meta, [$row]),
            'hiddenFields' => array_merge(
                $this->hiddenByDependency($meta, $row),
                $this->actionFieldNames($meta),
                array_column($parentLinks, 'typeField'),
            ),
            'actionPanels' => $this->actionPanels($meta, $row, $editableFields, $actor, $this->globalPermissions->grants($actor, \Xplaya\Core\Access\Permission\GlobalPermission::ActionAnswer)),
            'activity' => $this->activityFeed->build($meta, $type, $id, $row, $actor, $activity),
        ]));
    }

    /**
     * Los campos que el panel de acciones reemplaza: cada campo de botones
     * y su campo de respuesta. No se pintan como filas del detalle.
     *
     * @return array<int, string>
     */
    private function actionFieldNames(EntityMeta $meta): array
    {
        $names = [];
        foreach ($meta->fields as $field) {
            if ($field->actionsTarget !== null) {
                $names[] = $field->logicalName;
                $names[] = $field->actionsTarget;
            }
            if ($field->matrixActions) {
                $names[] = $field->logicalName;
            }
        }

        return $names;
    }

    /**
     * Un panel por campo de botones de acción con acciones ofrecidas en este
     * registro: los botones mientras no se haya respondido y la persona
     * pueda escribir el campo de respuesta, o la respuesta dada.
     *
     * @param array<string, mixed> $row
     * @param array<int, string> $editableFields
     * @return array<int, array{field: string, title?: ?string, buttons: array<int, array{value: string, label: string, bg: string, fg: string}>, answer: ?array{label: string, bg: string, fg: string}, canAnswer: bool}>
     */
    private function actionPanels(EntityMeta $meta, array $row, array $editableFields, \Xplaya\Core\Access\UserContext $actor, bool $mayAnswer): array
    {
        $panels = [];
        foreach ($meta->fields as $matrix) {
            if (!$matrix->matrixActions) {
                continue;
            }

            $rows = \Xplaya\Core\Access\MatrixValue::decode($row[$matrix->logicalName] ?? null);
            if ($rows === []) {
                continue;
            }

            $gray = ['bg' => EnumColor::GRAY, 'fg' => EnumColor::textColorFor(EnumColor::GRAY)];
            $buttons = [];
            $answer = null;
            $title = null;
            foreach ($rows as $actionRow) {
                $rowTitle = $actionRow[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_TITLE] ?? null;
                if ($title === null && is_string($rowTitle) && trim($rowTitle) !== '') {
                    $title = trim($rowTitle);
                }
                $code = (string) ($actionRow[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_CODE] ?? '');
                $label = (string) ($actionRow[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_LABEL] ?? $code);
                $color = $actionRow[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_COLOR] ?? null;
                $style = is_string($color) && $color !== ''
                    ? ['bg' => $color, 'fg' => EnumColor::textColorFor($color)]
                    : $gray;
                // A button carries who may answer it; one offered before that existed falls back to the role permission.
                $who = $actionRow[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_WHO] ?? null;
                $allowed = is_string($who) && $who !== '' ? \Xplaya\Core\Access\ActionAudience::allows($actor, $who) : $mayAnswer;
                $buttons[] = ['value' => $code, 'label' => $label, 'allowed' => $allowed] + $style;
                if (($actionRow[\Xplaya\Core\Access\Meta\MatrixColumn::ACTION_SELECTED] ?? false) === true) {
                    $answer = ['label' => $label] + $style;
                }
            }

            $panels[] = [
                'field' => $matrix->logicalName,
                'title' => $title,
                'buttons' => $buttons,
                'answer' => $answer,
                'canAnswer' => $answer === null && array_filter($buttons, static fn (array $b): bool => $b['allowed']) !== [],
            ];
        }

        foreach ($meta->fields as $palette) {
            if ($palette->actionsTarget === null) {
                continue;
            }

            $offeredRaw = $row[$palette->logicalName] ?? null;
            if (!is_string($offeredRaw) || $offeredRaw === '') {
                continue;
            }

            $offered = explode(',', $offeredRaw);
            $answerValue = $row[$palette->actionsTarget] ?? null;
            $answerValue = is_string($answerValue) && $answerValue !== '' ? $answerValue : null;

            $buttons = [];
            $answer = null;
            foreach ($palette->enumOptions as $option) {
                $color = $option->color ?? EnumColor::GRAY;
                $style = ['bg' => $color, 'fg' => EnumColor::textColorFor($color)];

                if ($answerValue !== null && $option->value === $answerValue) {
                    $answer = ['label' => $option->label] + $style;
                }
                if (in_array($option->value, $offered, true)) {
                    $buttons[] = ['value' => $option->value, 'label' => $option->label] + $style;
                }
            }

            if ($answerValue !== null && $answer === null) {
                $answer = ['label' => $answerValue, 'bg' => EnumColor::GRAY, 'fg' => EnumColor::textColorFor(EnumColor::GRAY)];
            }

            $panels[] = [
                'field' => $palette->logicalName,
                'buttons' => $buttons,
                'answer' => $answer,
                'canAnswer' => $answerValue === null && $mayAnswer,
            ];
        }

        return $panels;
    }

    /**
     * Campos que una dependencia oculta para este registro, según lo
     * guardado. Un campo oculto no se muestra en el detalle.
     *
     * @param array<string, mixed> $row
     * @return array<int, string>
     */
    private function hiddenByDependency(EntityMeta $meta, array $row): array
    {
        return $this->dependencyEvaluator->evaluate($meta->fieldDependencies, $row)->hiddenNames();
    }

    /**
     * Nombre lógico => 'phone'/'email'/'url'/'whatsapp' para todo campo
     * String con FieldFormat seteado - lo único que
     * entity/detail.html.twig necesita para decidir si una celda se pinta
     * como link clickeable en vez de texto plano, y de qué tipo. Un campo
     * sin formato, o de cualquier otro tipo, simplemente no aparece acá -
     * el mismo criterio "solo por razón positiva" que ya usa
     * RowMapper::toPayload().
     *
     * B035: un Link resuelve a una de estas cuatro etiquetas según su
     * LinkTemplate - deliberadamente NO se usa $field->format->value acá
     * (siempre 'url' para cualquier Link, por compatibilidad de
     * almacenamiento, ver el docblock de FieldFormat), sino la plantilla
     * real, para que la plantilla sepa distinguir un Link:mailto de un
     * Link:whatsapp aunque los dos compartan el mismo FieldFormat. Un
     * Link sin plantilla (fila sembrada antes de B035) cae en
     * LinkTemplate::Url, mismo comportamiento que ya tenía bajo el nombre
     * "Web". 'tel'/'mailto' colapsan a las mismas etiquetas 'phone'/
     * 'email' que ya usa Teléfono/Correo - misma rama de Twig para los
     * dos, sin duplicar el render de un link que se ve igual.
     *
     * @return array<string, string>
     */
    private function fieldFormats(EntityMeta $meta): array
    {
        $formats = [];
        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::String || $field->format === null) {
                continue;
            }

            if ($field->format === FieldFormat::Autonumber) {
                continue;
            }

            $formats[$field->logicalName] = match ($field->format) {
                FieldFormat::Autonumber => 'text',
                FieldFormat::Phone => 'phone',
                FieldFormat::Email => 'email',
                FieldFormat::Location => 'location',
                FieldFormat::Link => match ($field->linkTemplate ?? LinkTemplate::Url) {
                    LinkTemplate::Mailto => 'email',
                    LinkTemplate::Tel => 'phone',
                    LinkTemplate::Url => 'url',
                    LinkTemplate::Whatsapp => 'whatsapp',
                },
            };
        }

        return $formats;
    }

    /**
     * Nombre lógico => (valor crudo => [fondo, texto]) de los valores de
     * Lista que tienen color; la plantilla los pinta como insignia.
     *
     * @return array<string, array<string, array{bg: string, fg: string}>>
     */
    private function enumColors(EntityMeta $meta): array
    {
        $colors = [];
        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::Enum) {
                continue;
            }

            foreach ($field->enumOptions as $option) {
                if ($option->color !== null) {
                    $colors[$field->logicalName][$option->value] = ['bg' => $option->color, 'fg' => EnumColor::textColorFor($option->color)];
                }
            }
        }

        return $colors;
    }

    /**
     * Nombre lógico => (valor crudo guardado => etiqueta) para todo campo
     * `Enum` administrado CON catálogo cargado (B007,
     * FieldDefinition::$enumOptions ya viene armado desde EntityMeta - sin
     * ninguna consulta extra acá). entity/detail.html.twig lo usa para
     * mostrar la etiqueta en vez del código crudo; un valor que no
     * aparece en el mapa (catálogo vacío, o un valor cuya fila del
     * catálogo se borró después de guardarse en este registro) simplemente
     * no se resuelve - la plantilla cae al valor crudo, igual que un
     * `<select>` de solo lectura sin coincidencia.
     *
     * @return array<string, array<string, string>>
     */
    private function enumLabels(EntityMeta $meta): array
    {
        $labels = [];
        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::Enum || $field->enumOptions === []) {
                continue;
            }

            foreach ($field->enumOptions as $option) {
                $labels[$field->logicalName][$option->value] = $option->label;
            }
        }

        return $labels;
    }

    /**
     * Mismo mapa que enumLabels() (logicalName => valor crudo => etiqueta),
     * pero para un campo Lista con entidad fuente configurada (B034,
     * FieldDefinition::$enumSourceEntity) en vez de catálogo estático -
     * los dos son mutuamente excluyentes por campo (ver ese docblock), así
     * que sumar los dos mapas con "+" nunca pisa una clave con la otra.
     * A diferencia de enumLabels(), esta SÍ hace I/O - a lo sumo un
     * find() por campo con entidad fuente que $row realmente tenga un
     * valor (nunca uno por fila de una lista, solo hay UNA fila acá) -
     * mismo costo y mismo criterio que relationLabels() en
     * EntityCreatePageController/EntityEditPageController: un valor que
     * el actor no puede leer (o que ya no existe) simplemente no se
     * resuelve, la plantilla cae al valor crudo.
     *
     * @param array<string, mixed> $row
     * @return array<string, array<string, string>>
     */
    private function enumSourceLabels(EntityMeta $meta, array $row, UserContext $actor): array
    {
        $labels = [];

        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::Enum || $field->enumSourceEntity === null) {
                continue;
            }

            $value = $row[$field->logicalName] ?? null;
            if ($value === null || $value === '' || !$this->entities->has($field->enumSourceEntity)) {
                continue;
            }

            try {
                $targetRow = $this->dataAccess->find($field->enumSourceEntity, (string) $value, $actor);
            } catch (AccessException) {
                continue;
            }

            if ($targetRow === null) {
                continue;
            }

            $targetMeta = $this->entities->get($field->enumSourceEntity);
            $labels[$field->logicalName][(string) $value] = RecordLabel::of($targetMeta, $targetRow, (string) $value);
        }

        return $labels;
    }

    /**
     * Nombre logico del campo FK ("{relacion}Id") => etiqueta del registro
     * destino, para toda relacion `BelongsTo` que $row tenga con un valor
     * cargado - pedido explicito de Cristian: "En la vista detalle en
     * SimulacionCredito el 'Cliente id' se ve como ID, debe verse su dato
     * (name)". Mismo patron, casi al caracter, que
     * EntityCreatePageController::relationLabels()/
     * EntityEditPageController::relationLabels() - la diferencia es que
     * esos dos resuelven $currentValues (lo que el actor esta por guardar,
     * o lo que ya trae el formulario de edicion) y este resuelve $row (el
     * registro ya guardado que se esta mostrando) - por lo demas, identico:
     * un find() por relacion con valor, etiqueta = primer campo de listado
     * del destino (mismo campo que relatedSections()/enumSourceLabels() ya
     * usan), y "no se resuelve" (relacion sin valor, actor sin Read sobre
     * el destino, o fila destino borrada despues) simplemente no entra al
     * mapa - entity/detail.html.twig cae a `{{ value }}` (el id crudo)
     * exactamente igual que antes de que este metodo existiera, nunca a un
     * texto inventado.
     *
     * A diferencia de enumSourceLabels() (Enum con entidad fuente, B034),
     * esto es para una relacion BelongsTo de verdad
     * (Access\Meta\RelationDefinition, RelationType::BelongsTo) - los dos
     * mecanismos son independientes, un campo nunca es de los dos tipos a
     * la vez, asi que no hay ninguna clave que puedan pisarse entre si (van
     * a variables de plantilla separadas de todas formas).
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function relationLabels(EntityMeta $meta, array $row, UserContext $actor): array
    {
        $labels = [];

        foreach ($meta->relations as $relation) {
            if ($relation->type !== RelationType::BelongsTo) {
                continue;
            }

            $fkField = $relation->name . 'Id';
            $value = $row[$fkField] ?? null;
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
     * The polymorphic parent of the record (a "link parent" relation, stored
     * as a type column plus an id column) as ONE linkable field: id column
     * => the parent's type, id and label, so the page shows "Padre" with a
     * link instead of two raw columns. Only when the person can read that
     * parent; otherwise the raw columns stay as they are.
     *
     * @param array<string, mixed> $row
     * @return array<string, array{typeField: string, type: string, id: string, label: string}>
     */
    private function parentLinks(EntityMeta $meta, array $row, UserContext $actor): array
    {
        $links = [];

        foreach ($meta->relations as $relation) {
            if ($relation->type !== RelationType::LinkParent) {
                continue;
            }

            $typeField = $relation->name . 'Type';
            $idField = $relation->name . 'Id';
            $parentType = (string) ($row[$typeField] ?? '');
            $parentId = (string) ($row[$idField] ?? '');
            if ($parentType === '' || $parentId === '' || !$this->entities->has($parentType)) {
                continue;
            }

            try {
                $parentRow = $this->dataAccess->find($parentType, $parentId, $actor);
            } catch (AccessException) {
                continue;
            }
            if ($parentRow === null) {
                continue;
            }

            $links[$idField] = [
                'typeField' => $typeField,
                'type' => $parentType,
                'id' => $parentId,
                'label' => RecordLabel::of($this->entities->get($parentType), $parentRow, $parentId),
            ];
        }

        return $links;
    }

    /**
     * Campo FK de cada relación BelongsTo => entidad a la que apunta, para que
     * la plantilla convierta el nombre del registro relacionado en un enlace a
     * su detalle (la etiqueta ya viene resuelta por relationLabels(), que solo
     * la entrega si la persona puede leer ese registro).
     *
     * @return array<string, string>
     */
    private function relationTargets(EntityMeta $meta): array
    {
        $targets = [];
        foreach ($meta->relations as $relation) {
            if ($relation->type === RelationType::BelongsTo) {
                $targets[$relation->name . 'Id'] = $relation->targetEntity;
            }
        }

        return $targets;
    }

    /**
     * B005: el lado HasOne de una relación Uno a Uno se muestra como campo
     * simple - decisión explícita de Cristian frente a reusar el panel de
     * "registros relacionados" que HasMany/ManyToMany reciben en
     * relatedSections() (ver B005). A diferencia
     * de relationLabels() (que resuelve una columna FK que YA está en
     * $row, porque BelongsTo vive físicamente en ESTA entidad), un HasOne
     * no tiene columna propia - la columna FK vive del lado BelongsTo, en
     * la OTRA entidad - así que no hay forma de leerlo de $row: hace falta
     * su propia consulta relate() con limit:1, la misma que relatedSections()
     * ya usa para HasMany/ManyToMany, salvo que acá a lo sumo puede haber
     * una fila (la restricción UNIQUE en la base lo garantiza, aunque esta
     * consulta ni siquiera depende de eso: simplemente toma la primera y
     * única fila que encuentre).
     *
     * Sin field_definition propio, este "campo" no puede vivir dentro de
     * $meta->detailLayout (esa configuración solo conoce columnas reales) -
     * se muestra en su propia franja fija en el template, igual que
     * relatedSections() ya hace para su propio panel, nunca como parte del
     * layout administrable.
     *
     * @return list<array{name: string, targetEntity: string, label: ?string, id: ?string}>
     */
    /**
     * La franja fija de "quién y cuándo" que se muestra arriba del layout
     * administrable de detalle - a diferencia de éste, NO es configurable
     * por administrador: son los mismos cinco datos, en el mismo lugar,
     * para cualquier entidad. Un dato que esta entidad ni siquiera declara
     * (User no tiene assignedUserId ni participa de entity_team, por
     * ejemplo) se omite del todo - nunca se muestra vacío.
     *
     * El chequeo de seguridad de siempre sigue aplicando, sin ningún atajo
     * nuevo: assignedUserId es un campo Standard, así que solo aparece acá
     * si ya vino en $row - lo que quiere decir que FieldSecurity ya lo dejó
     * pasar para este actor. createdById/createdAt/modifiedById/modifiedAt
     * son System (RowMapper::toPayload()), así que siempre vienen en $row,
     * ningún rol puede ocultarlos. "Equipos" pasa por el mismo
     * DataAccess::relate() que ya usa relatedSections() para cualquier otra
     * relación - un actor sin acceso a Team, o una entidad que ni declara
     * la relación "teams", simplemente no muestra esa línea.
     *
     * "Usuario asignado" y "Equipos" son además editables desde acá mismo
     * (canEditAssignment/canEditTeams): NO es un permiso nuevo, es la misma
     * autorización que DataAccess::update() ya exige para esos dos campos
     * desde siempre (assertMayAssign()/resolveTeams()) - lo único nuevo es
     * un botón que llama a ese mismo update() con un payload de un solo
     * campo, en vez de obligar a pasar por el formulario de edición
     * completo. canEditAssignment refleja $editableFields (B003: calculado
     * una sola vez en __invoke() - la misma lista que ya gobierna qué
     * campos se ven editables en entity/edit.html.twig, y ahora también
     * "canEdit" del bloque de acciones); canEditTeams solo refleja si la
     * entidad participa de entity_team - update() sigue siendo el único
     * que decide a qué equipos en particular, tirando
     * TeamOutOfScopeException si el actor pide uno fuera de su alcance.
     *
     * @param array<string, mixed> $row
     * @param array<int, string> $editableFields
     * @return array{
     *     assignedUser: ?array{id: string, label: string},
     *     canEditAssignment: bool,
     *     createdBy: ?array{id: string, label: string},
     *     createdAt: mixed,
     *     modifiedBy: ?array{id: string, label: string},
     *     modifiedAt: mixed,
     *     teams: array<int, array{id: string, label: string}>,
     *     teamsLabel: ?string,
     *     canEditTeams: bool,
     * }
     */
    private function auditInfo(EntityMeta $meta, string $type, string $id, array $row, UserContext $actor, array $editableFields): array
    {
        $teams = $this->teams($meta, $type, $id, $actor);

        return [
            'assignedUser' => $this->userField($row, 'assignedUserId', $actor),
            'canEditAssignment' => $meta->supportsOwnScope && in_array('assignedUserId', $editableFields, true),
            'createdBy' => $this->userField($row, 'createdById', $actor),
            'createdAt' => $row['createdAt'] ?? null,
            'modifiedBy' => $this->userField($row, 'modifiedById', $actor),
            'modifiedAt' => $row['modifiedAt'] ?? null,
            'teams' => $teams ?? [],
            'teamsLabel' => $teams === null ? null : ($teams === [] ? '—' : implode(', ', array_map(
                static fn (array $team): string => $team['label'],
                $teams,
            ))),
            'canEditTeams' => $meta->supportsTeamScope,
        ];
    }

    /**
     * Resuelve un id de usuario (assignedUserId/createdById/modifiedById) a
     * su nombre para mostrar - un find() más, ni distinto ni más permisivo
     * que cualquier otro: si este actor no puede leer User en absoluto,
     * degrada al id crudo en vez de romper toda la página (mismo "revelar
     * lo mínimo" que ya usa relatedSections() para una relación cuyo
     * destino este actor no alcanza).
     *
     * @param array<string, mixed> $row
     * @return ?array{id: string, label: string}
     */
    private function userField(array $row, string $key, UserContext $actor): ?array
    {
        if (!array_key_exists($key, $row)) {
            return null;
        }

        $userId = $row[$key];
        if (!is_string($userId) || $userId === '') {
            return null;
        }

        try {
            $user = $this->dataAccess->find('User', $userId, $actor);
        } catch (AccessException) {
            $user = null;
        }

        return ['id' => $userId, 'label' => (string) ($user['name'] ?? $userId)];
    }

    /**
     * Equipos del registro, vía entity_team - la misma relación ManyToMany
     * que TaskDefinition ya declara como "teams". entity_team es genérica
     * (entity_type/entity_id/team_id), compartida por toda entidad con
     * alcance de equipo - no una tabla puente por entidad - así que un
     * registro puede pertenecer a más de un equipo, y mostrar esto no
     * necesita ninguna columna nueva. null significa "esta entidad ni
     * siquiera participa de entity_team" (User, Team) - la franja entera se
     * omite; una lista vacía es un registro sin equipos todavía
     * (auditInfo() la convierte en "—").
     *
     * Account y Contact llegan también a null, pero por un motivo distinto:
     * $meta->supportsTeamScope sigue en true para las dos (el alcance
     * 'team' sigue exigido tal cual, ScopeResolver lo lee de forma
     * independiente de esto), pero ninguna declara ya una relación "teams"
     * - se perdió al convertirlas en entidades de usuario - así que
     * relate() tira InvalidArgumentException y cae en el mismo catch. La
     * franja "Equipos" desaparece del detalle para estas dos entidades,
     * nada más.
     *
     * Devuelve la lista cruda (no solo la etiqueta ya unida) porque
     * también sirve para precargar los "chips" removibles del modal de
     * edición de equipos - el mismo dato, dos vistas.
     *
     * @return ?array<int, array{id: string, label: string}>
     */
    private function teams(EntityMeta $meta, string $type, string $id, UserContext $actor): ?array
    {
        if (!$meta->supportsTeamScope) {
            return null;
        }

        try {
            $result = $this->dataAccess->relate($type, $id, 'teams', new QueryCriteria(limit: self::RELATED_LIMIT), $actor);
        } catch (AccessException|\InvalidArgumentException) {
            return null;
        }

        return array_map(
            static fn (array $team): array => ['id' => (string) $team['id'], 'label' => (string) ($team['name'] ?? $team['id'])],
            $result->rows,
        );
    }

    /**
     * B045: nombre logico => (valor crudo => valor ya formateado), para
     * todo campo Date/Time/DateTime segun el formato global configurado en
     * "/admin/settings" (Admin\SystemSettingsAdministrator::getDateFormat()/
     * getTimeFormat() - nunca revientan por falta de configuracion, caen a
     * un default razonable). Mismo mecanismo de deduplicacion por VALOR
     * UNICO que enumSourceLabels()/relationLabels() de mas arriba, aunque
     * acá no hace falta por costo (formatear no hace I/O) sino por
     * consistencia de forma con entity/detail.html.twig, que ya sabe leer
     * "campo => valor crudo => lo que se muestra" para esos otros casos.
     * $rows con una sola fila (esta pagina) o varias (mismo metodo,
     * duplicado en EntityListPageController) resuelve igual.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<string, string>>
     */
    private function dateDisplayValues(EntityMeta $meta, array $rows): array
    {
        $dateFields = [];
        foreach ($meta->fields as $field) {
            if (in_array($field->type, [FieldType::Date, FieldType::Time, FieldType::DateTime], true)) {
                $dateFields[$field->logicalName] = $field;
            }
        }

        if ($dateFields === []) {
            return [];
        }

        $dateFormat = $this->systemSettings->getDateFormat();
        $timeFormat = $this->systemSettings->getTimeFormat();

        $values = [];
        foreach ($rows as $row) {
            foreach ($dateFields as $logicalName => $field) {
                $raw = $row[$logicalName] ?? null;
                if (!is_string($raw) || $raw === '' || isset($values[$logicalName][$raw])) {
                    continue;
                }

                $values[$logicalName][$raw] = $this->formatDateValue($field, $raw, $dateFormat, $timeFormat);
            }
        }

        return $values;
    }

    /**
     * Precision "Solo mes y ano" (Access\Meta\DatePrecision::MonthYear)
     * solo tiene sentido para FieldType::Date - un Time/DateTime nunca la
     * tiene (Admin\SchemaSynchronizer::addField() la rechaza para
     * cualquier otro tipo), asi que ni se consulta acá.
     */
    private function formatDateValue(FieldDefinition $field, string $raw, DateDisplayFormat $dateFormat, TimeDisplayFormat $timeFormat): string
    {
        return match ($field->type) {
            FieldType::Time => $timeFormat->render($raw) ?? $raw,
            FieldType::Date => ($field->datePrecision ?? DatePrecision::Full) === DatePrecision::MonthYear
                ? ($dateFormat->renderMonthYear($raw) ?? $raw)
                : ($dateFormat->render($raw) ?? $raw),
            FieldType::DateTime => $this->formatDateTimeValue($raw, $dateFormat, $timeFormat),
            default => $raw,
        };
    }

    /**
     * $raw: 'YYYY-MM-DD HH:MM:SS', lo que MySQL/MariaDB siempre entrega
     * para una columna DATETIME. Sin espacio (dato corrupto/legado raro) se
     * formatea solo la parte de fecha, en vez de reventar.
     */
    private function formatDateTimeValue(string $raw, DateDisplayFormat $dateFormat, TimeDisplayFormat $timeFormat): string
    {
        $parts = explode(' ', $raw, 2);
        $datePart = $dateFormat->render($parts[0]) ?? $parts[0];

        if (!isset($parts[1])) {
            return $datePart;
        }

        $timePart = $timeFormat->render($parts[1]) ?? $parts[1];

        return $datePart . ' ' . $timePart;
    }

    /**
     * Roles and teams a user belongs to, as plain names. They live in their own
     * tables, outside the generic related-records panel, so the detail would
     * otherwise not show them at all.
     *
     * @return array{roles: array<int, string>, teams: array<int, string>}
     */
    private function userMemberships(string $userId, UserContext $actor): array
    {
        $names = function (string $relation, string $entity) use ($userId, $actor): array {
            if (!$this->entities->has($entity)) {
                return [];
            }

            try {
                $result = $this->dataAccess->relate('User', $userId, $relation, new QueryCriteria(limit: 50), $actor);
            } catch (AccessException | \InvalidArgumentException) {
                return [];
            }

            return array_map(static fn (array $row): string => (string) ($row['name'] ?? $row['id']), $result->rows);
        };

        return ['roles' => $names('roles', 'Role'), 'teams' => $names('teams', 'Team')];
    }

    /**
     * The columns of each matrix field, for the template to draw its rows.
     *
     * @return array<string, list<array{value: string, label: string, type: string}>>
     */
    private function matrixColumns(EntityMeta $meta): array
    {
        $result = [];
        foreach ($meta->fields as $field) {
            if ($field->type === FieldType::Matrix) {
                $result[$field->logicalName] = array_map(
                    static fn (\Xplaya\Core\Access\Meta\MatrixColumn $c): array => ['value' => $c->name, 'label' => $c->label, 'type' => $c->type->value],
                    $field->matrixColumns,
                );
            }
        }

        return $result;
    }

    /** @return list<string> logical names of the entity's file fields */
    private function fileFieldNames(EntityMeta $meta): array
    {
        $names = [];
        foreach ($meta->fields as $field) {
            if ($field->type === FieldType::File) {
                $names[] = $field->logicalName;
            }
        }

        return $names;
    }
}
