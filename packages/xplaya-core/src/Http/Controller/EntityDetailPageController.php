<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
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
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;
use Xplaya\Core\Access\FieldDependencyEvaluator;
use Xplaya\Core\Http\FormDependencyRules;
use Xplaya\Core\Http\NumberFields;
use Xplaya\Core\Http\RecordLabel;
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
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
        private readonly SystemSettingsAdministrator $systemSettings,
        private readonly FieldDependencyEvaluator $dependencyEvaluator,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}', name: 'xplaya_entity_detail', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, string $id): Response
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

        return new Response($this->twig->render('@XplayaCore/entity/detail.html.twig', [
            'type' => $type,
            'id' => $id,
            'layoutRows' => $meta->detailLayout->rows,
            'row' => $row,
            'recordLabel' => RecordLabel::of($meta, $row, $id),
            'neighbours' => $this->dataAccess->neighbours($type, $id, $actor),
            'canEdit' => $editableFields !== [],
            'canDelete' => $this->dataAccess->isDeletable($type, $id, $actor),
            'audit' => $this->auditInfo($meta, $type, $id, $row, $actor, $editableFields),
            'relatedSections' => $this->relatedSections($meta, $type, $id, $actor, $row),
            'fieldFormats' => $this->fieldFormats($meta),
            'enumLabels' => $this->enumLabels($meta) + $this->enumSourceLabels($meta, $row, $actor),
            'enumColors' => $this->enumColors($meta),
            'numberFields' => NumberFields::of($meta),
            'relationLabels' => $this->relationLabels($meta, $row, $actor),
            'relationTargets' => $this->relationTargets($meta),
            'relationBlocks' => $this->relationBlocks($meta, $type, $id, $actor, $row),
            'dateDisplayValues' => $this->dateDisplayValues($meta, [$row]),
            'hiddenFields' => $this->hiddenByDependency($meta, $row),
        ]));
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

            $formats[$field->logicalName] = match ($field->format) {
                FieldFormat::Phone => 'phone',
                FieldFormat::Email => 'email',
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
     * Campos Uno a Uno y paneles de registros relacionados en una sola
     * secuencia, ordenada por la posición configurada en layout/relations
     * (las relaciones sin posición quedan al final: primero los campos
     * Uno a Uno, luego los paneles).
     *
     * @param array<string, mixed> $row
     * @return list<array{kind: string, position: ?int, item: array<string, mixed>}>
     */
    private function relationBlocks(EntityMeta $meta, string $type, string $id, UserContext $actor, array $row): array
    {
        $blocks = [];
        foreach ($this->oneToOneFields($meta, $type, $id, $actor) as $field) {
            $blocks[] = ['kind' => 'field', 'position' => $field['position'], 'item' => $field];
        }
        foreach ($this->relatedSections($meta, $type, $id, $actor, $row) as $section) {
            $blocks[] = ['kind' => 'panel', 'position' => $section['position'], 'item' => $section];
        }

        usort($blocks, static fn (array $a, array $b): int => ($a['position'] ?? PHP_INT_MAX) <=> ($b['position'] ?? PHP_INT_MAX));

        return $blocks;
    }

    private function oneToOneFields(EntityMeta $meta, string $type, string $id, UserContext $actor): array
    {
        $fields = [];
        $lockedRelations = $this->dataAccess->lockedRelations($type, $id, $actor);

        $orderedRelations = array_values($meta->relations);
        usort($orderedRelations, static fn (RelationDefinition $a, RelationDefinition $b): int => ($a->position ?? PHP_INT_MAX) <=> ($b->position ?? PHP_INT_MAX));

        foreach ($orderedRelations as $relation) {
            if ($relation->type !== RelationType::HasOne || !$relation->visible) {
                continue;
            }

            try {
                $result = $this->dataAccess->relate($type, $id, $relation->name, new QueryCriteria(limit: 1), $actor);
            } catch (AccessException) {
                // Mismo criterio que relatedSections(): el lado destino fue
                // borrado sin cascada, se omite el campo en vez de romper
                // toda la página.
                continue;
            } catch (\InvalidArgumentException) {
                // EntityMeta::columnFor() sobre el campo FK, borrado
                // directamente del lado BelongsTo sin borrar la relación -
                // mismo criterio de nuevo.
                continue;
            }

            $targetRow = $result->rows[0] ?? null;
            $label = null;
            $targetId = null;

            if ($targetRow !== null) {
                $targetId = isset($targetRow['id']) ? (string) $targetRow['id'] : null;
                $targetMeta = $this->entities->get($relation->targetEntity);
                $label = RecordLabel::of($targetMeta, $targetRow, '');
                $label = $label === '' ? null : $label;
            }

            $fields[] = [
                'name' => $relation->name,
                'locked' => in_array($relation->name, $lockedRelations, true),
                'targetEntity' => $relation->targetEntity,
                'label' => $label,
                'id' => $label === null ? null : $targetId,
                'position' => $relation->position,
            ];
        }

        return $fields;
    }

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
     * Texto de una celda de la tabla compacta de registros relacionados:
     * un campo que apunta a otro registro (relación BelongsTo o Lista con
     * entidad fuente) muestra el nombre de ese registro, y una Lista con
     * catálogo muestra su etiqueta, nunca el valor guardado. Lo que no se
     * puede resolver (sin permiso de lectura, registro borrado) cae al
     * valor crudo.
     *
     * @param array<string, mixed> $targetRow
     */
    private function relatedCell(EntityMeta $targetMeta, string $fieldName, array $targetRow, UserContext $actor): string
    {
        $raw = $targetRow[$fieldName] ?? null;
        if ($raw === null || $raw === '') {
            return '';
        }

        if (is_bool($raw)) {
            return $raw ? 'Sí' : 'No';
        }

        $value = (string) $raw;
        $field = $targetMeta->fieldByLogicalName($fieldName);

        if ($field !== null && $field->type === FieldType::Decimal) {
            return NumberFields::format($raw, (NumberFields::of($targetMeta)[$fieldName] ?? null) === NumberFields::MONEY);
        }

        $targetEntity = null;
        foreach ($targetMeta->relations as $relation) {
            if ($relation->type === RelationType::BelongsTo && $relation->name . 'Id' === $fieldName) {
                $targetEntity = $relation->targetEntity;
                break;
            }
        }

        if ($targetEntity === null && $field !== null && $field->type === FieldType::Enum) {
            foreach ($field->enumOptions as $option) {
                if ($option->value === $value) {
                    return $option->label;
                }
            }
            $targetEntity = $field->enumSourceEntity;
        }

        if ($targetEntity === null || !$this->entities->has($targetEntity)) {
            return $value;
        }

        $cacheKey = $targetEntity . "\0" . $value;
        if (!array_key_exists($cacheKey, $this->relatedCellLabels)) {
            try {
                $found = $this->dataAccess->find($targetEntity, $value, $actor);
            } catch (AccessException) {
                $found = null;
            }

            $this->relatedCellLabels[$cacheKey] = $found === null
                ? $value
                : RecordLabel::of($this->entities->get($targetEntity), $found, $value);
        }

        return $this->relatedCellLabels[$cacheKey];
    }

    /**
     * One entry per HasMany relation with no junction table, plus (B004)
     * every admin-declared ManyToMany relation with a dedicated junction
     * table - the two shapes EntityRelationAttachController/
     * EntityRelationDetachController know how to write to.
     * RelationDefinition::$isManaged is what excludes a hardcoded
     * ManyToMany (Task.teams, User.roles/teams, Team.users, Role.users):
     * those stay read-only wherever they already surface today (the
     * "Equipos" audit strip, a dedicated permissions/roles screen), never
     * gaining a second, generic attach/detach panel here. A relation this
     * actor cannot read at all (no access to the target entity) is
     * silently omitted rather than shown empty or erroring the whole page -
     * same "reveal nothing extra" instinct as find()'s 404 above.
     *
     * @return array<int, array{name: string, targetEntity: string, columns: array<int, string>, rows: array<int, array{id: string, cells: array<int, string>}>, total: int, canCreateChild: bool, canEditChild: bool, canDetach: bool, canDeleteChild: bool, showCreateButton: bool, showAttachButton: bool}>
     */
    private function relatedSections(EntityMeta $meta, string $type, string $id, UserContext $actor, array $row): array
    {
        $sections = [];
        $lockedRelations = $this->dataAccess->lockedRelations($type, $id, $actor);

        // Orden configurado en layout/relations (las que no tienen posición
        // quedan al final, en su orden natural) y paneles ocultos omitidos.
        $orderedRelations = array_values($meta->relations);
        usort($orderedRelations, static fn (RelationDefinition $a, RelationDefinition $b): int => ($a->position ?? PHP_INT_MAX) <=> ($b->position ?? PHP_INT_MAX));

        foreach ($orderedRelations as $relation) {
            $isForeignKeyHasMany = $relation->type === RelationType::HasMany && $relation->viaTable === null;
            $isManagedManyToMany = $relation->type === RelationType::ManyToMany && $relation->viaTable !== null && $relation->isManaged;

            if (!$isForeignKeyHasMany && !$isManagedManyToMany) {
                continue;
            }

            if (!$relation->visible) {
                continue;
            }

            try {
                $result = $this->dataAccess->relate($type, $id, $relation->name, new QueryCriteria(limit: self::RELATED_LIMIT), $actor);
            } catch (AccessException) {
                // Incluye UnknownEntityException (subclase de AccessException) -
                // el lado destino de esta relación fue borrado
                // (SchemaSynchronizer::deleteEntity()) sin cascada a propósito.
                continue;
            } catch (\InvalidArgumentException) {
                // EntityMeta::columnFor() sobre el campo FK que la relación
                // necesita - lo tira cuando ese campo fue borrado directamente
                // (SchemaSynchronizer::deleteField()) sin borrar la
                // relación en sí, la misma decisión "sin cascada". Omitir la
                // sección en vez de romper toda la página, mismo criterio que
                // el caso de arriba.
                continue;
            }

            $targetMeta = $this->entities->get($relation->targetEntity);

            // B041: la tabla compacta ahora muestra TODAS las columnas de
            // $targetMeta->smallListFields (ya resuelto por EntityMeta -
            // ver su docblock: lo que la *Definition de código declaró, o
            // 'name'/'description' filtrado contra los campos reales), en
            // vez de una sola etiqueta armada a partir de listFields[0].
            // Sin ninguna columna configurable (entidad sin 'name' ni
            // 'description', y sin declarar la suya propia) se cae al
            // mismo listFields[0] de siempre, para no dejar la sección
            // completamente en blanco.
            $columns = $targetMeta->smallListFields;
            if ($columns === []) {
                $fallbackField = $targetMeta->layout->listFields[0] ?? null;
                $columns = $fallbackField !== null ? [$fallbackField] : [];
            }

            $rows = array_map(
                fn (array $targetRow): array => [
                    'id' => (string) $targetRow['id'],
                    'label' => RecordLabel::of($targetMeta, $targetRow, (string) $targetRow['id']),
                    'cells' => array_map(
                        fn (string $field): string => $this->relatedCell($targetMeta, $field, $targetRow, $actor),
                        $columns,
                    ),
                ],
                $result->rows,
            );

            // Una dependencia del padre puede dejar esta relación de solo
            // lectura según su estado: el panel sigue visible, pero sin
            // agregar, seleccionar, quitar ni modificar. Solo UX: el
            // servidor lo exige igual (DataAccess::assertRelationUnlocked()).
            $locked = in_array($relation->name, $lockedRelations, true);

            $sections[] = [
                'name' => $relation->name,
                'position' => $relation->position,
                'locked' => $locked,
                'lockedBy' => $locked ? $this->lockCondition($meta, $relation->name, $row, $actor) : null,
                'targetEntity' => $relation->targetEntity,
                'columns' => $columns,
                // Pedido de Cristian, con capturas: ancho explícito por
                // columna, configurable en layout/small-list (ver el
                // docblock de Access\Meta\Layout::$smallListColumnWidths) -
                // una columna ausente de este mapa reparte el espacio
                // sobrante proporcionalmente, mismo comportamiento de
                // siempre.
                'columnWidths' => $targetMeta->layout->smallListColumnWidths,
                'rows' => $rows,
                'total' => $result->total,
                // B037: "Nuevo {hijo}" solo tiene sentido para el caso FK
                // (crear un hijo y asociarlo automaticamente es asignarle
                // su propio campo FK, algo que ManyToMany no tiene - ver
                // el docblock de EntityCreatePageController::
                // parentContext()) y solo si el actor puede de verdad
                // crear esa entidad (DataAccess::creatableFieldNames(),
                // mismo criterio "revelar lo minimo" que canCreate en
                // EntityListPageController) - un rol de solo lectura sobre
                // el hijo no ve el boton.
                'canCreateChild' => !$locked && $isForeignKeyHasMany && $this->dataAccess->creatableFieldNames($relation->targetEntity, $actor) !== [],
                // B041: "Editar" en modal por fila - mismo caso FK que
                // canCreateChild de arriba (editar un hijo en un modal
                // embebido necesita el mismo contexto de padre/relación
                // recíproca que EntityCreatePageController::parentContext()
                // ya exige para crear). A diferencia de canCreateChild, no
                // se filtra por creatableFieldNames acá: un actor sin
                // ningún campo editable igual puede abrir el modal y ver
                // el formulario en solo lectura (mismo comportamiento que
                // la pantalla de edición de página completa) - el enforcement
                // real sigue siendo DataAccess::update().
                'canEditChild' => !$locked && $isForeignKeyHasMany && $this->dataAccess->canEditAny($relation->targetEntity, $actor),
                // Relacionar / quitar: en el caso FK edita el campo de
                // relación del hijo (permiso de edición sobre el hijo); en
                // Muchos a Muchos edita este registro. Solo UX: el servidor
                // sigue decidiendo.
                'canChangeLinks' => !$locked && ($isForeignKeyHasMany
                    ? $this->dataAccess->canEditAny($relation->targetEntity, $actor)
                    : $this->dataAccess->editableFieldNames($type, $id, $actor) !== []),
                // B048, pedido de Cristian: "los botones ... son opcionales
                // segun contexto del proceso y relacion padre-hijo" - esto
                // es "mostrar el botón a este actor si nada más lo impide"
                // (RelationDefinition::effectiveShowCreateButton()/
                // effectiveShowAttachButton() resuelven la cadena completa:
                // la excepción de ESTA relación puntual, Admin\SchemaSynchronizer::
                // setRelationButtonLayout(), gana; si no hay ninguna, cae al
                // default GLOBAL de $targetMeta como hijo de cualquier
                // padre, Access\Meta\Layout::$smallListShowCreateButton/
                // $smallListShowAttachButton; si tampoco hay eso, true). Ni
                // uno ni otro es un control de seguridad - la vista/plantilla
                // sigue combinando esto con canCreateChild (el permiso real)
                // para "Nuevo"; el botón "Seleccionar registros relacionados"
                // no tenía ningún permiso propio previo a esto, así que
                // showAttachButton es la ÚNICA condición nueva para él.
                // "Quitar" en una relación FK deja en blanco el campo de
                // relación del hijo; si ese campo es requerido el guardado
                // siempre falla, así que el botón no se ofrece y, con
                // permiso de borrado sobre el hijo, se ofrece "Eliminar".
                'canDetach' => $isManagedManyToMany || !$this->reciprocalFkIsRequired($targetMeta, $relation, $type),
                'canDeleteChild' => !$locked && $isForeignKeyHasMany && $this->dataAccess->canDeleteAny($relation->targetEntity, $actor),
                'showCreateButton' => $relation->effectiveShowCreateButton($targetMeta->layout->smallListShowCreateButton ?? true),
                'showAttachButton' => $relation->effectiveShowAttachButton($targetMeta->layout->smallListShowAttachButton ?? true),
            ];
        }

        return $sections;
    }

    /**
     * Qué condición mantiene bloqueada una relación, para el aviso del
     * panel: la primera regla de solo lectura de esa relación que se cumple
     * con este registro. Etiquetas y valores se resuelven en la plantilla.
     *
     * @param array<string, mixed> $row
     * @return array{field: string, operator: string, values: array<int, string>}|null
     */
    private function lockCondition(EntityMeta $meta, string $relationName, array $row, UserContext $actor): ?array
    {
        foreach ($meta->fieldDependencies as $rule) {
            if ($rule->targetField !== $relationName || $rule->effect !== DependencyEffect::ReadOnly) {
                continue;
            }

            if ($this->dependencyEvaluator->evaluate([$rule], $row)->isReadOnly($relationName)) {
                return [
                    'field' => $rule->controllerField,
                    'operator' => $rule->operator->value,
                    'values' => FormDependencyRules::valueLabels($meta, $rule->controllerField, $rule->values, function (string $entity, string $targetId) use ($actor): ?string {
                        try {
                            $found = $this->dataAccess->find($entity, $targetId, $actor);

                            return $found === null || !$this->entities->has($entity)
                                ? null
                                : RecordLabel::of($this->entities->get($entity), $found, $targetId);
                        } catch (AccessException) {
                            return null;
                        }
                    }),
                ];
            }
        }

        return null;
    }

    /** Whether the child's foreign-key field pointing back at $parentType cannot be left empty. */
    private function reciprocalFkIsRequired(EntityMeta $targetMeta, RelationDefinition $relation, string $parentType): bool
    {
        $belongsToName = $relation->counterpartName;
        if ($belongsToName === null) {
            foreach ($targetMeta->relations as $candidate) {
                if ($candidate->type === RelationType::BelongsTo && $candidate->targetEntity === $parentType) {
                    $belongsToName = $candidate->name;
                    break;
                }
            }
        }
        if ($belongsToName === null) {
            return false;
        }

        $field = $targetMeta->fieldByLogicalName($belongsToName . 'Id');

        return $field !== null && ($field->required || !$field->nullable);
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
}
