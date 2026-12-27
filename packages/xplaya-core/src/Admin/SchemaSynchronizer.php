<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\DefaultRolePermissionGatewayInterface;
use Xplaya\Core\Access\Contract\EntityFormulaGatewayInterface;
use Xplaya\Core\Access\Contract\FieldDependencyGatewayInterface;
use Xplaya\Core\Access\Contract\FieldEnumValueGatewayInterface;
use Xplaya\Core\Access\Contract\FieldSequenceGatewayInterface;
use Xplaya\Core\Access\Contract\ExpressionEvaluatorInterface;
use Xplaya\Core\Access\Contract\FormulaEvaluatorInterface;
use Xplaya\Core\Access\Exception\FormulaException;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\LabelAdminGatewayInterface;
use Xplaya\Core\Access\Contract\LayoutGatewayInterface;
use Xplaya\Core\Access\Contract\ListLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\SearchLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\SmallDetailLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\SmallListLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\RelationButtonLayoutGatewayInterface;
use Xplaya\Core\Access\Contract\MenuGatewayInterface;
use Xplaya\Core\Access\Contract\RelationGatewayInterface;
use Xplaya\Core\Access\Contract\SchemaGatewayInterface;
use Xplaya\Core\Access\Contract\SchemaJobDispatcherInterface;
use Xplaya\Core\Access\Contract\SchemaLockInterface;
use Xplaya\Core\Access\Meta\BoolIcon;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\DependencyEffect;
use Xplaya\Core\Access\Meta\EnumColor;
use Xplaya\Core\Access\Meta\DependencyOperator;
use Xplaya\Core\Access\Meta\FieldDependency;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\Autonumber;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\JunctionNaming;
use Xplaya\Core\Access\Meta\LinkTemplate;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Meta\SchemaJobStatus;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\RelatedPath;
use Xplaya\Core\Access\SchemaJob;
use Xplaya\Core\Schema\EntityRegistry;

/**
 * The one authorized path from "an administrator wants this" to "the table
 * matches". Covers: creating an entity, adding a field when
 * the operation is instant, and changing a field's type via
 * expand-and-contract. Type-change is the only operation that
 * touches the lock and the async machinery - the other two stay fully
 * synchronous, exactly as before.
 *
 * Lives in the Admin layer reserved in deptrac.yaml since before this
 * class existed - the one layer of the core allowed to depend on both
 * Access and Schema, because it is the part that will not travel in a
 * trimmed-down xplaya/access package. It never imports a
 * Symfony class (CLAUDE.md regla 13) - SchemaJobDispatcherInterface and
 * SchemaLockInterface are the seams into Messenger and Lock.
 */
final class SchemaSynchronizer
{
    /** FieldType::Id is always the synthesized primary key - never an admin-chosen type. */
    private const UNSUPPORTED_FIELD_TYPES = [FieldType::Id];

    /**
     * Only conversions where MySQL's CAST() is deterministic and does not
     * silently lose or reject data are allowed - notably,
     * nothing converts *into* Int, Decimal, or DateTime from text, because
     * that is exactly where a real row's data can turn out not to be
     * convertible and the backfill would fail mid-way for a reason no one
     * could have predicted from the type alone.
     *
     * @var array<string, list<FieldType>>
     */
    private const SUPPORTED_TYPE_TRANSITIONS = [
        'Int' => [FieldType::Decimal, FieldType::String, FieldType::Text],
        'Decimal' => [FieldType::String, FieldType::Text],
        'Bool' => [FieldType::Int],
        'DateTime' => [FieldType::String],
        // B045: mismo motivo que 'DateTime' arriba - CAST(fecha AS CHAR)/
        // CAST(hora AS CHAR) son deterministas y nunca pierden ni
        // rechazan datos. Nada convierte HACIA Date/Time (no aparecen
        // como clave acá) - misma razón que nada convierte hacia
        // Int/Decimal/DateTime desde texto: una fila real podría no ser
        // una fecha/hora válida, y el backfill fallaría a mitad de camino
        // por un motivo que el tipo solo no permite predecir.
        'Date' => [FieldType::String],
        'Time' => [FieldType::String],
    ];

    private const LOCK_RESOURCE = 'xplaya_schema_sync';
    private const LOCK_TTL_SECONDS = 300.0;

    public function __construct(
        private readonly SchemaGatewayInterface $schema,
        private readonly IdGeneratorInterface $ids,
        private readonly SchemaJobDispatcherInterface $dispatcher,
        private readonly SchemaLockInterface $lock,
        private readonly EntityMetaProviderInterface $entities,
        private readonly FormulaEvaluatorInterface $formulas,
        private readonly EntityFormulaGatewayInterface $entityFormulas,
        private readonly LayoutGatewayInterface $layouts,
        private readonly ListLayoutGatewayInterface $listLayouts,
        private readonly SmallListLayoutGatewayInterface $smallListLayouts,
        private readonly SmallDetailLayoutGatewayInterface $smallDetailLayouts,
        private readonly RelationButtonLayoutGatewayInterface $relationButtonLayouts,
        private readonly RelationGatewayInterface $relations,
        private readonly FieldEnumValueGatewayInterface $enumValues,
        private readonly DefaultRolePermissionGatewayInterface $defaultRolePermissions,
        private readonly MenuGatewayInterface $menu,
        private readonly EntityRegistry $codeEntities,
        private readonly LabelAdminGatewayInterface $labels,
        private readonly string $defaultLocale,
        private readonly TableNaming $naming = new TableNaming(),
        private readonly ?ExpressionEvaluatorInterface $expressions = null,
        private readonly ?FieldDependencyGatewayInterface $dependencies = null,
        private readonly ?SearchLayoutGatewayInterface $searchLayouts = null,
        private readonly ?FieldSequenceGatewayInterface $sequences = null,
    ) {
    }

    /**
     * Provisions an empty table with system columns only, gated by
     * is_ready until information_schema confirms it exists. Also seeds
     * `entity_type` - the exact use that catalog table was built for
     * (database/schema.sql §1).
     *
     * supportsOwnScope/supportsTeamScope ahora tienen default `true`
     * (decisión de Cristian, revisada tras probar la primera versión de
     * esto: quitarlas del todo del formulario resultaba confuso apenas
     * apareciera una entidad de verdad auxiliar/técnica que no necesita
     * dueño ni equipo). Toda entidad de negocio nace CON la franja fija de
     * auditoría salvo que quien llama pase explícitamente `false` - el
     * checkbox del formulario nace tildado, y `xplaya:schema:create-entity`
     * acepta `--no-own-scope`/`--no-team-scope` para el mismo opt-out.
     * User/Team/Role siguen fuera de esto - no pasan por createEntity(),
     * son EntityRegistry con supportsOwnScope()/supportsTeamScope()
     * hardcodeados en false, y esa exclusión no cambia.
     */
    public function createEntity(
        string $name,
        string $tableName,
        bool $supportsOwnScope = true,
        bool $supportsTeamScope = true,
        bool $editableByDefault = false,
        ?string $label = null,
        ?string $labelPlural = null,
    ): void {
        // Bug fix: el chequeo contra entity_definition (la fuente de
        // verdad siempre fresca, nunca cacheada) va PRIMERO. Antes de que
        // invalidate() existiera esto no importaba - entities->has() de mas
        // abajo evaluaba una cache que jamas se actualizaba sola, asi que un
        // $name que YA era una entidad de base de datos (creada por una
        // llamada anterior a este mismo createEntity(), por ejemplo) igual
        // devolvia has()=false y caia en el chequeo de abajo con el mensaje
        // correcto. Invalidando la cache al final de este metodo (ver el
        // final), has() vuelve a ser fiable - pero entonces, si el chequeo de
        // EntityRegistry fuera primero, dispararia el mensaje ("ya existe
        // como entidad de código") para un nombre que en realidad es una
        // entidad de BASE DE DATOS - enganoso. En este orden, el caso mas
        // comun (duplicado contra la base) sale primero con el mensaje
        // correcto, y solo si no es eso se pregunta si el nombre choca con
        // EntityRegistry.
        if ($this->schema->findEntityDefinitionByName($name) !== null) {
            throw new \LogicException(sprintf('Ya existe una entidad llamada "%s".', $name));
        }

        if ($this->entities->has($name)) {
            throw new \LogicException(sprintf(
                '"%s" ya existe como entidad de código (EntityRegistry) - no se puede crear otra con ese '
                . 'nombre. Si lo que buscas es agregarle campos, usa enableCustomization() en vez de createEntity().',
                $name,
            ));
        }

        $id = $this->ids->generate();

        // DDL primero, metadata despues - mismo motivo que addField() mas
        // abajo: un CREATE TABLE que falla (nombre de tabla invalido para
        // el motor, disco lleno, lo que sea) no debe dejar una fila de
        // entity_definition/entity_type huerfana bloqueando reintentos con
        // el mismo nombre para siempre.
        $this->schema->createEntityTable($tableName, $supportsOwnScope);

        $this->verifySystemColumns($tableName, $supportsOwnScope);

        $this->schema->insertEntityDefinition($id, $name, $tableName, $supportsOwnScope, $supportsTeamScope, $editableByDefault);
        $this->schema->insertEntityTypeCatalogRow($name);

        // Sin esto, una entidad nueva nace con SOLO columnas de
        // sistema (id/created_at/modified_at/.../deleted) - ninguna de
        // ellas entra en Layout::listFields (DbEntityMetaProvider::toMeta()
        // arma el listado a partir de los campos de NEGOCIO, ver esa
        // clase), así que el listado quedaba sin nada que mostrar salvo la
        // columna de acciones. `name`/`detail` son campos de negocio
        // comunes a cualquier entidad - se provisionan igual que
        // addField() los provisionaría a mano (misma provisionField(),
        // DDL primero), así que ya aparecen en el listado y el detalle sin
        // tocar Layout ni ninguna plantilla: DbEntityMetaProvider deriva
        // el layout de field_definition automáticamente. Los dos quedan
        // anulables: 'detail' (Text) no puede ser NOT NULL en absoluto
        // (addField() mismo lo rechaza, MySQL no admite DEFAULT en TEXT), y
        // 'name' anulable evita inventar un default arbitrario para un
        // campo que es, por naturaleza, distinto en cada fila.
        $this->provisionField($name, 'name', 'name', FieldType::String, nullable: true, defaultValue: null, isPersonalData: false);
        $this->provisionField($name, 'detail', 'detail', FieldType::Text, nullable: true, defaultValue: null, isPersonalData: false);

        // A diferencia de un campo agregado con addField() (que sí tiene
        // un "Nombre"/"Nombre en plural" en su propio formulario, ver
        // field_new.html.twig), 'name'/'detail' los agrega este método
        // sin que nadie los tipee - sin esto, ninguno de los dos tenía
        // fila en xplaya_label al crear la entidad, así que el fallback
        // humanize() (Http\Labels::field()) los mostraba en inglés
        // ('Name'/'Detail') hasta que un administrador creara la fila a
        // mano desde entities/Label - exactamente el mismo problema que
        // este trabajo (B029) vino a evitar para la entidad misma. Texto
        // fijo en español, sembrado siempre (no depende de $label/
        // $labelPlural): mismo mecanismo (setLabel(), upsert - revive o
        // actualiza una fila cargada a mano antes de que la entidad
        // existiera, nunca la duplica), editable después desde
        // entities/Label como cualquier otro labelKey - por ejemplo para
        // "Descripción" en vez de "Detalle" en un rubro donde ese es el
        // término usado (ver el ejemplo en el docblock de
        // LabelDefinition).
        $this->setLabel($name, 'name', 'Nombre');
        $this->setLabel($name, 'detail', 'Detalle');

        $this->schema->markEntityReady($id);

        // Sin esto, la entidad recién creada nace sin ninguna
        // fila en xplaya_role_permission - "sin establecer deniega"
        // se aplica también acá, así que ni el rol marcado como
        // administrador podría usarla hasta que alguien insertara permisos
        // a mano (lo que pasó con "pqr"). Corre DESPUÉS de markEntityReady():
        // si esto fallara, mejor una entidad ready pero sin accesos
        // automáticos (arreglable desde Roles) que una entidad a medio
        // crear por un error en un paso que ni siquiera toca su DDL.
        foreach ($this->defaultRolePermissions->findRoleIdsGrantingFullAccessByDefault() as $roleId) {
            $this->defaultRolePermissions->grantFullEntityAccess($roleId, $name);
        }

        // Sin esto, una entidad creada por el Entity Manager no
        // aparece en ningun lado de la navegacion - hay que conocer la URL
        // a mano para llegar a ella. Mismo espiritu que los dos pasos de
        // arriba: nace usable de una, visible, al final
        // del nivel superior del menu (un administrador la puede mover a
        // un grupo o esconder despues desde /admin/menu).
        $this->menu->appendEntityItem($name);

        // "Nombre" (label) es opcional a proposito - createEntity() ya
        // andaba sin esto, y un $label vacio o ausente deja la entidad
        // resolviendo su nombre para mostrar via el fallback de siempre
        // (Http\Labels::humanize($name), ver DbEntityMetaProvider). Cuando
        // SI llega, setLabel() escribe la fila base en xplaya_label - el
        // mismo labelKey ('EntityName') que un administrador podia crear a
        // mano desde entities/Label, ahora sin tener que adivinar como
        // escribirlo para un nombre con espacios/tildes ("Esta si").
        $this->setLabel($name, null, (string) $label);

        // Mismo criterio para el plural ('EntityName.plural',
        // Http\Labels::entityPlural()) - igual de opcional, igual de
        // no-op si viene vacio.
        $this->setLabel($name, null, (string) $labelPlural, plural: true);

        // Bug fix: sin esto, el has() de mas arriba (evaluado ANTES
        // de que la entidad existiera, a proposito) dejaba memoizada esa
        // foto vieja para el resto del request/test - cualquier has()/get()
        // posterior sobre $name seguia viendo la entidad como inexistente
        // aunque la fila ya estuviera en la base (ver
        // CompositeEntityMetaProvider::invalidate()).
        $this->entities->invalidate();
    }

    /**
     * Opens a CODE-defined entity (EntityRegistry - Account, Contact,
     * Task, User, Team, Role) up to addField(). Unlike
     * createEntity(), the table already exists with its system columns
     * already in place, so this never runs CREATE TABLE and never touches
     * xplaya_entity_type (already seeded for these six names by
     * database/schema.sql §1 - inserting again would violate its
     * PRIMARY KEY(name)). It only anchors a row so addField() has an
     * entity_definition_id to hang field_definition rows off of.
     *
     * The table name and scope flags are read from EntityMeta rather than
     * accepted as parameters, on purpose - they are not a NEW fact an
     * administrator is asserting, they are what EntityRegistry already
     * says about this entity, and repeating them by hand here would be
     * one more place they could drift out of sync with code.
     */
    public function enableCustomization(string $name): void
    {
        if (!$this->entities->has($name)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $name));
        }

        if ($this->schema->findEntityDefinitionByName($name) !== null) {
            throw new \LogicException(sprintf('"%s" is already customizable (or already a managed entity).', $name));
        }

        $meta = $this->entities->get($name);
        $id = $this->ids->generate();

        $this->schema->insertEntityDefinition(
            $id,
            $name,
            $this->naming->logical($meta->table),
            $meta->supportsOwnScope,
            $meta->supportsTeamScope,
        );
        $this->schema->markEntityReady($id);
    }

    /**
     * Toggles is_customizable without touching a single field_definition
     * row - turning it off blocks FUTURE addField() calls, it
     * never deprecates or removes fields already added. Works on either
     * kind of managed entity: one createEntity() made from scratch, or one
     * enableCustomization() opened up - both have a row to flip.
     */
    public function setCustomizable(string $name, bool $isCustomizable): void
    {
        $entity = $this->schema->findEntityDefinitionByName($name)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $name));

        $this->schema->setEntityCustomizable($entity['id'], $isCustomizable);
    }

    /**
     * Activa o apaga el historial de actividad de una entidad ya administrada.
     * Invalida el catálogo: el interruptor viaja en EntityMeta y DataAccess lo
     * lee en cada escritura.
     */
    public function setRecordsHistory(string $name, bool $recordsHistory): void
    {
        $entity = $this->schema->findEntityDefinitionByName($name)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $name));

        $this->schema->setEntityRecordsHistory($entity['id'], $recordsHistory);
        $this->entities->invalidate();
    }

    /**
     * The options of an entity DEFINED IN CODE (Task, Role, Label...): whether
     * fields can be added, whether the list goes straight to editing and
     * whether the activity history is kept. What the class says is the
     * default; a choice that matches it is not stored, so the entity keeps
     * following the class, and a different one is stored as an exception.
     * An entity that has never been opened gets its row now (the exceptions
     * need somewhere to live).
     */
    public function setSystemEntityOptions(string $name, bool $customizable, bool $editableByDefault, bool $recordsHistory): void
    {
        if (!$this->isCodeDefined($name)) {
            throw new \LogicException(sprintf('"%s" no está definida en código.', $name));
        }

        if ($this->schema->findEntityDefinitionByName($name) === null) {
            $this->enableCustomization($name);
        }

        $entity = $this->schema->findEntityDefinitionByName($name)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $name));
        $code = $this->codeEntities->get($name);

        $this->schema->setEntityCustomizable($entity['id'], $customizable);
        $this->schema->setEntityCodeOverrides(
            $entity['id'],
            $editableByDefault === $code->editableByDefault ? null : $editableByDefault,
            $recordsHistory === $code->recordsHistory ? null : $recordsHistory,
        );
        $this->entities->invalidate();
    }

    /**
     * Changes who a record can belong to: its assigned user ("own") and its
     * teams ("team"). Works on any entity with a row, and opens an entity
     * defined in code first. Turning "own" on adds the assigned_user_id
     * column when the table does not have it yet (an entity created, or
     * defined, without it); turning anything off keeps the column and
     * its data, and the permissions already set at that level simply stop
     * applying, since the engine reads the flags from the catalog.
     */
    public function setScope(string $name, bool $supportsOwnScope, bool $supportsTeamScope): void
    {
        // An entity defined in code is opened first (its row is where the
        // choice lives); the catalog then adds the assigned user field and
        // the teams relation the class did not declare.
        if ($this->isCodeDefined($name) && $this->schema->findEntityDefinitionByName($name) === null) {
            $this->enableCustomization($name);
        }

        $entity = $this->schema->findEntityDefinitionByName($name)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $name));

        if ($supportsOwnScope && !isset($this->schema->describeColumns($entity['tableName'])['assigned_user_id'])) {
            $this->schema->addColumn($entity['tableName'], 'assigned_user_id', FieldType::Id, true, null);
        }

        $this->schema->setEntityScope($entity['id'], $supportsOwnScope, $supportsTeamScope);
        $this->entities->invalidate();
    }

    /**
     * (B039) Toggles edit_by_default sobre una entidad YA administrada -
     * a diferencia de setCustomizable(), esto SÍ invalida el catálogo de
     * EntityMeta: edit_by_default forma parte de EntityMeta::$editableByDefault
     * (EntityListPageController lo necesita en cada render de la vista
     * lista), mientras que is_customizable nunca viajó a EntityMeta - solo
     * gatea addField() leyendo la fila fresca en cada llamada.
     */
    public function setEditableByDefault(string $name, bool $editableByDefault): void
    {
        $entity = $this->schema->findEntityDefinitionByName($name)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $name));

        $this->schema->setEntityEditableByDefault($entity['id'], $editableByDefault);
        $this->entities->invalidate();
    }

    /**
     * Adds a field, only when it classifies as instant:
     * nullable, or NOT NULL with an explicit default. Anything else is
     * rejected outright - there is no queue in this phase to send it to.
     *
     * @return string The new field's id (B036: addCurrencyField() lo
     *     usaba para marcar el tercer campo del bundle - antes
     *     de eso, ningún llamador leía este valor, así que devolverlo
     *     recién ahora es seguro).
     */
    public function addField(
        string $entityName,
        string $logicalName,
        string $columnName,
        FieldType $type,
        bool $nullable,
        ?string $defaultValue = null,
        bool $isPersonalData = false,
        ?FieldFormat $format = null,
        ?string $label = null,
        ?string $labelPlural = null,
        ?LinkTemplate $linkTemplate = null,
        ?string $validationPattern = null,
        ?string $helpText = null,
        ?DatePrecision $datePrecision = null,
        array $matrixColumns = [],
        bool $matrixActions = false,
    ): string {
        if (in_array($type, self::UNSUPPORTED_FIELD_TYPES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'FieldType::%s is not supported by this phase of SchemaSynchronizer.',
                $type->name,
            ));
        }

        // $format es una pista de formato SOLO para texto corto (VARCHAR) -
        // Teléfono/Correo/Link no son un FieldType nuevo a propósito (ver
        // FieldFormat), así que este es el único lugar que impide colarlo
        // en un Int, un DateTime, etc.
        if ($format !== null && $type !== FieldType::String) {
            throw new \InvalidArgumentException(sprintf(
                'El formato "%s" solo aplica a campos de tipo "Texto corto" (String), no a "%s".',
                $format->value,
                $type->name,
            ));
        }

        // B035: $linkTemplate es obligatorio para todo Link NUEVO (a
        // diferencia de $format en general, que puede faltar) - un campo
        // Link sin plantilla no tiene forma de saber cómo armar su link
        // clickeable. La única excepción es una fila `Link` sembrada
        // ANTES de B035 (imposible de crear por esta vía desde ahora), que
        // cada consumidor trata como LinkTemplate::Url - ver el docblock
        // de FieldFormat.
        if ($linkTemplate !== null && $format !== FieldFormat::Link) {
            throw new \InvalidArgumentException(sprintf(
                'La plantilla de enlace "%s" solo aplica a un campo de tipo "Link".',
                $linkTemplate->value,
            ));
        }

        if ($format === FieldFormat::Link && $linkTemplate === null) {
            throw new \InvalidArgumentException(
                'Un campo "Link" necesita elegir una plantilla: correo (mailto:), teléfono (tel:), '
                . 'web (https://) o WhatsApp.',
            );
        }

        // Patrón de validación (regex) libre para cualquier campo de texto
        // - eje ortogonal a $format (un campo puede tener los dos a la
        // vez, ver Access\RowMapper::toColumns()). Se valida acá, al
        // crear el campo, que el patrón COMPILE como regex - más vale
        // rechazarlo ahora con un mensaje claro que descubrir recién en el
        // primer guardado de un registro que el administrador escribió
        // algo que ni siquiera es una expresión regular válida.
        if ($validationPattern !== null) {
            if (!in_array($type, [FieldType::String, FieldType::Text], true)) {
                throw new \InvalidArgumentException(sprintf(
                    'El patrón de validación solo aplica a campos de tipo "Texto corto" o "Texto largo", no a "%s".',
                    $type->name,
                ));
            }

            if (mb_strlen($validationPattern) > 255) {
                throw new \InvalidArgumentException('El patrón de validación no puede superar los 255 caracteres.');
            }

            if (@preg_match('#' . $validationPattern . '#u', '') === false) {
                throw new \InvalidArgumentException('El patrón de validación no es una expresión regular válida.');
            }
        }

        // Un folio autonumérico lo pone el sistema: la columna queda anulable
        // y sin valor por defecto (los registros anteriores a él no tienen
        // folio), y no admite un patrón propio.
        if ($format === FieldFormat::Autonumber) {
            if (!$nullable || $defaultValue !== null) {
                throw new \InvalidArgumentException('Un campo autonumérico no puede ser NOT NULL ni tener un valor por defecto: déjalo anulable y sin valor por defecto.');
            }
            if ($validationPattern !== null) {
                throw new \InvalidArgumentException('Un campo autonumérico no admite un patrón de validación: el sistema arma su valor.');
            }
            if ($this->sequences === null) {
                throw new \LogicException('La numeración automática no está disponible en esta instalación.');
            }
        }

        // B044: texto de ayuda ("?") - a diferencia de $format/$linkTemplate/
        // $validationPattern, no tiene ninguna restricción de $type: tiene
        // sentido en cualquier campo (un Bool, un DateTime, un Enum, no solo
        // texto). Solo se valida un largo máximo razonable para un texto que
        // se muestra en un popover, nunca su contenido.
        if ($helpText !== null && mb_strlen($helpText) > 500) {
            throw new \InvalidArgumentException('El texto de ayuda no puede superar los 500 caracteres.');
        }

        // B045: $datePrecision solo tiene sentido en un campo "Fecha" -
        // null en cualquier otro tipo, forzado acá (mismo criterio que
        // $linkTemplate solo con FieldFormat::Link, más arriba). A
        // diferencia de $linkTemplate (obligatorio para todo Link nuevo),
        // acá SÍ hay un default razonable sin ninguna ambigüedad - "Fecha
        // completa" es la lectura más natural de un campo Date sin nada
        // elegido explícitamente - así que, a diferencia de Link, un
        // valor ausente nunca se rechaza: se completa solo.
        if ($datePrecision !== null && $type !== FieldType::Date) {
            throw new \InvalidArgumentException(sprintf(
                'La precisión de fecha solo aplica a un campo de tipo "Fecha", no a "%s".',
                $type->name,
            ));
        }

        if ($type === FieldType::Date) {
            $datePrecision ??= DatePrecision::Full;
        }

        // Un archivo guarda solo el id de su fila de archivo: siempre anulable y sin DEFAULT.
        if (in_array($type, [FieldType::File, FieldType::Files], true) && (!$nullable || $defaultValue !== null)) {
            throw new \InvalidArgumentException('Un campo de archivo no puede ser NOT NULL ni tener un valor por defecto de columna: déjalo anulable.');
        }

        // Una matriz necesita sus columnas (y solo ella las lleva); como una
        // columna JSON no admite DEFAULT, siempre es anulable.
        if ($matrixActions && $type !== FieldType::Matrix) {
            throw new \InvalidArgumentException('Los botones de acción solo aplican a una matriz.');
        }
        if ($matrixActions) {
            // Las tres columnas base van siempre primero; las que agregue el administrador son extra.
            $base = array_map(static fn (MatrixColumn $c): string => $c->name, MatrixColumn::actionBase());
            foreach ($matrixColumns as $column) {
                if (in_array($column->name, $base, true)) {
                    throw new \InvalidArgumentException(sprintf('La columna «%s» ya viene incluida en los botones de acción.', $column->name));
                }
            }
            $matrixColumns = [...MatrixColumn::actionBase(), ...$matrixColumns];
        }
        if ($type === FieldType::Matrix) {
            if ($matrixColumns === []) {
                throw new \InvalidArgumentException('Una matriz necesita al menos una columna.');
            }
            if (count($matrixColumns) > MatrixColumn::MAX_COLUMNS) {
                throw new \InvalidArgumentException(sprintf('Una matriz admite hasta %d columnas.', MatrixColumn::MAX_COLUMNS));
            }
            if (!$nullable || $defaultValue !== null) {
                throw new \InvalidArgumentException('Una matriz no puede ser NOT NULL ni tener un valor por defecto de columna: déjala anulable.');
            }
        } elseif ($matrixColumns !== []) {
            throw new \InvalidArgumentException(sprintf('Las columnas solo aplican a una matriz, no a "%s".', $type->name));
        }

        // TEXT/BLOB/GEOMETRY/JSON columns cannot carry a DEFAULT other than
        // NULL in MySQL/MariaDB (error 1101) - this is a real, unconditional
        // restriction of those column types, not a quirk of one server
        // version. FieldType::Text maps to TEXT (SchemaGateway::sqlTypeFor()),
        // so a non-null default for it can never reach addColumn()'s
        // ALTER TABLE without failing. Checked before the generic NOT NULL
        // rule below so a Text + NOT NULL combination gets one message that
        // explains WHY it can never be satisfied, not the generic one.
        if ($type === FieldType::Text && !$nullable) {
            throw new \InvalidArgumentException(
                'Un campo "Texto largo" no puede ser NOT NULL: MySQL/MariaDB no admite un DEFAULT '
                . '(salvo NULL) en columnas TEXT, así que nunca podría cumplir el invariante '
                . '"NOT NULL necesita un default explícito" de más abajo. Déjalo '
                . 'anulable, o usa "Texto corto" si el campo tiene que ser obligatorio.',
            );
        }

        if ($type === FieldType::Text && $defaultValue !== null) {
            throw new \InvalidArgumentException(
                'Un campo "Texto largo" no puede tener un valor por defecto: MySQL/MariaDB no '
                . 'admite DEFAULT (salvo NULL) en columnas TEXT. Deja el valor por defecto vacío.',
            );
        }

        // Un campo "Lista" recién creado no tiene ningún valor en su
        // catálogo todavía (B007: el catálogo se carga DESPUÉS de crear el
        // campo, desde "Valores" en el detalle de la entidad) - no hay
        // ningún valor real que pueda servir de default obligatorio, y
        // como editField() nunca permite endurecer nullable -> NOT NULL
        // (ver su docblock), esta restricción queda fija para siempre en
        // cualquier campo Lista creado por esta vía.
        if ($type === FieldType::Enum && !$nullable) {
            throw new \InvalidArgumentException(
                'Un campo "Lista" no puede ser NOT NULL: todavía no existe ningún valor en su catálogo '
                . 'al crear el campo (se carga después, desde "Valores"). Déjalo anulable.',
            );
        }

        if ($type === FieldType::Enum && $defaultValue !== null) {
            throw new \InvalidArgumentException(
                'Un campo "Lista" no puede tener un valor por defecto al crearlo: todavía no existe '
                . 'ningún valor en su catálogo. Deja el valor por defecto vacío.',
            );
        }

        if (!$nullable && $defaultValue === null) {
            throw new \InvalidArgumentException(
                'A NOT NULL field needs an explicit default - MariaDB fills silence with implicit '
                . 'values (empty string, zero) instead of stopping you.',
            );
        }

        $fieldId = $this->provisionField($entityName, $logicalName, $columnName, $type, $nullable, $defaultValue, $isPersonalData, $format, $linkTemplate, $validationPattern, $helpText, $datePrecision, $matrixColumns, $matrixActions);

        if ($format === FieldFormat::Autonumber) {
            // El folio no se repite nunca: un índice único lo garantiza aunque
            // dos altas lleguen a la vez, y el contador arranca en 1.
            $entity = $this->schema->findEntityDefinitionByName($entityName)
                ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));
            $this->schema->addUniqueKey($entity['tableName'], $columnName, withDeleted: true);
            $this->sequences?->create($entityName, $logicalName, '', Autonumber::DEFAULT_PAD_LENGTH, 1);
        }

        // Mismo "Nombre" opcional que createEntity(), mismo labelKey base
        // ('EntityName.fieldName') que field_new.html.twig ya construia
        // del lado del cliente solo para autocompletar "Nombre logico"/
        // "Columna fisica" - antes se descartaba (el input no tenia
        // `name`), asi que ningun campo nacia con una fila en xplaya_label
        // pese a lo que field_new.html.twig sugeria. Corregido de una: si
        // no se pasa, el fallback de siempre (humanize($logicalName)) sigue
        // igual.
        $this->setLabel($entityName, $logicalName, (string) $label);

        // Mismo plural que createEntity() ('EntityName.fieldName.plural') -
        // extension natural de la misma convencion, a pedido de Cristian
        // ("estandariza"). Ningun llamador la resuelve todavia (no existe
        // un Http\Labels::fieldPlural() - B029), asi que esto solo
        // siembra la fila para cuando haga falta, sin romper nada hoy.
        $this->setLabel($entityName, $logicalName, (string) $labelPlural, plural: true);

        return $fieldId;
    }

    /**
     * "Campo tipo Moneda" (B036): UNA opción en la pantalla "Agregar
     * campo" que por dentro provisiona TRES campos comunes y una línea de
     * fórmula - deliberadamente NO un FieldType nuevo, que hubiera exigido
     * tocar RowMapper, Infrastructure\Persistence\SchemaGateway,
     * Http\EntityFormFields y cada plantilla que asume "un campo lógico,
     * una columna física" (ver el docblock de
     * Infrastructure\Formula\SymfonyFormulaEvaluator, sección B036, para
     * la mecánica exacta de related() sobre un campo B034).
     *
     * Provisiona, en este orden:
     *   1. "{$baseLogicalName}" (Decimal) - el monto, tal cual lo escribe
     *      el usuario. "Requerido"/"Datos personales" aplican SOLO acá,
     *      nunca a los otros dos campos - no tendría sentido pedir el
     *      selector de moneda o el calculado "requeridos" por separado.
     *   2. "{$baseLogicalName}MonedaId" (Enum con entidad fuente 'Moneda',
     *      B034) - el selector de moneda. Siempre anulable: misma
     *      restricción que ya aplica addField() a cualquier campo Lista
     *      recién creado (su catálogo - acá, los registros de Moneda - se
     *      resuelve en vivo, nunca al crear el campo). Su label se fija
     *      SIEMPRE en "Moneda" (setLabel() más abajo, incondicional, sin
     *      importar $label/$labelPlural del monto) - pedido explícito de
     *      Cristian: a diferencia del monto y su calculado, este selector
     *      nunca necesita un nombre propio por entidad.
     *   3. "{$baseLogicalName}Convertido" (Decimal, solo lectura) - el
     *      resultado, jamás editable a mano
     *      (Access\FieldSecurity::editableFields()).
     * y deja en el campo "{base}Convertido" su propio cálculo (valor por
     * defecto calculado, campo de solo lectura), sin tocar el script de
     * fórmula de la entidad:
     *   related("{base}MonedaId") ? {base} * related("{base}MonedaId")['tasaConversion'] : {base}
     * Sin moneda elegida el monto ya está en la moneda base del sistema.
     *
     * related() se llama DOS VECES a propósito en esa misma expresión: una vez
     * como guarda (¿hay moneda seleccionada?) y otra para leer
     * tasaConversion. Verificado contra el parser/evaluator reales de
     * Symfony\Component\ExpressionLanguage: `related(...)['clave']` sin
     * guarda revienta con RuntimeException ("Unable to get an item of
     * non-array") en cuanto el picker de moneda está vacío - el estado
     * normal de un registro nuevo antes de que el usuario elija moneda,
     * ya que esta versión (a propósito, ver el docblock de este método)
     * NO autocompleta la moneda a la base del sistema. `?? null` sobre el
     * resultado NO alcanza para evitarlo: NullCoalesceNode solo propaga
     * "is_null_coalesce" cuando el nodo a su izquierda ES directamente el
     * GetAttrNode del acceso `[...]`, y acá ese acceso queda anidado
     * dentro de una multiplicación, no en la raíz - de ahí el ternario en
     * vez de `??`. El costo es un SELECT de más por PK cuando SÍ hay
     * moneda (2 en vez de 1) - aceptable: sigue siendo O(1) por línea de
     * fórmula, nunca una consulta dentro de un loop. No hay forma de
     * evaluar related() una sola vez y reusar el resultado: cada línea del
     * script es una única expresión de ExpressionLanguage sin variables
     * intermedias (ver el docblock de la clase).
     *
     * Los nombres de columna de los campos 2 y 3 se derivan del nombre
     * lógico (mismo patrón snake_case que el motor usa en todos lados -
     * creditLimit/credit_limit, tasaConversion/tasa_conversion - nunca
     * elegido por el administrador): a diferencia de un campo común, acá
     * no tiene sentido pedirle tres pares nombre-lógico/columna-física
     * para una sola opción de "Tipo".
     *
     * Sin atomicidad entre los tres ALTER TABLE y el UPDATE de fórmula: el
     * DDL de MySQL/MariaDB hace commit por sentencia de todas formas, así
     * que una atomicidad real entre columnas nunca fue posible aunque este
     * método la simulara - se apoya en la atomicidad POR CAMPO que
     * provisionField() ya documenta (DDL primero, metadata después, todo o
     * nada por campo), no en una garantía más fuerte de la que la base de
     * datos puede dar.
     */
    public function addCurrencyField(
        string $entityName,
        string $baseLogicalName,
        string $baseColumnName,
        ?string $label = null,
        ?string $labelPlural = null,
        bool $required = false,
        ?string $requiredDefault = null,
        bool $isPersonalData = false,
        ?string $helpText = null,
    ): void {
        $monedaLogicalName = $baseLogicalName . 'MonedaId';
        $convertidoLogicalName = $baseLogicalName . 'Convertido';

        // Los tres nombres se validan ANTES de crear el primero: si solo
        // chocara el segundo o el tercero, el monto ya habría quedado
        // creado (columna y definición) sin los demás.
        $entityForCheck = $this->schema->findEntityDefinitionByName($entityName);
        if ($entityForCheck !== null) {
            $existingColumns = $this->schema->describeColumns($entityForCheck['tableName']);
            $bundle = [
                $baseLogicalName => $baseColumnName,
                $monedaLogicalName => self::snakeCase($monedaLogicalName),
                $convertidoLogicalName => self::snakeCase($convertidoLogicalName),
            ];
            foreach ($bundle as $name => $column) {
                $this->assertLogicalNameFree($entityForCheck['id'], $entityName, $name);
                if (isset($existingColumns[$column])) {
                    throw new \LogicException(sprintf(
                        'La columna física "%s" ya existe en la tabla de "%s" - probablemente de otro campo. '
                        . 'Elige un nombre de columna distinto.',
                        $column,
                        $entityName,
                    ));
                }
            }
        }

        $this->addField(
            $entityName,
            $baseLogicalName,
            $baseColumnName,
            FieldType::Decimal,
            nullable: true,
            isPersonalData: $isPersonalData,
            label: $label,
            labelPlural: $labelPlural,
            helpText: $helpText,
        );

        // Sin el `if ($required)` que tenia antes: setFieldRequired() se
        // llama SIEMPRE, igual que SchemaAddFieldPageController hace para
        // un campo comun (no-Moneda) - antes, si el administrador cargaba
        // "Valor por defecto" pero dejaba "Requerido" sin marcar, la
        // llamada entera se saltaba y el valor jamas llegaba a
        // updateFieldRequired()/la base de datos, sin ningun aviso.
        $this->setFieldRequired($entityName, $baseLogicalName, $required, $requiredDefault);

        $this->addField(
            $entityName,
            $monedaLogicalName,
            self::snakeCase($monedaLogicalName),
            FieldType::Enum,
            nullable: true,
        );
        $this->setFieldEnumSource($entityName, $monedaLogicalName, 'Moneda');
        // Label fijo, incondicional - ver el docblock de este método. No
        // depende de $label/$labelPlural (esos son del monto, nunca del
        // selector).
        $this->setLabel($entityName, $monedaLogicalName, 'Moneda');

        $this->addField(
            $entityName,
            $convertidoLogicalName,
            self::snakeCase($convertidoLogicalName),
            FieldType::Decimal,
            nullable: true,
        );
        // Solo lectura: nadie lo teclea, solo lo llena la fórmula de la entidad.
        $this->setFieldReadOnly($entityName, $convertidoLogicalName, true);
        $this->entities->invalidate();

        // El cálculo vive en el propio campo (no en el script de la
        // entidad): sin moneda elegida el monto ya está en la moneda base
        // del sistema, así que se copia tal cual.
        $this->setFieldDefaultExpression($entityName, $convertidoLogicalName, sprintf(
            'related("%s") ? %s * related("%s")[\'tasaConversion\'] : %s',
            $monedaLogicalName,
            $baseLogicalName,
            $monedaLogicalName,
            $baseLogicalName,
        ));
    }

    /**
     * camelCase -> snake_case para los nombres de columna que
     * addCurrencyField() deriva sin preguntarle al administrador (ver su
     * docblock) - mismo patrón que ya usa el resto del motor
     * (creditLimit/credit_limit, tasaConversion/tasa_conversion), nunca
     * antes escrito como función porque en cualquier otro lado el
     * administrador tipea la columna a mano.
     */
    private static function snakeCase(string $camel): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $camel));
    }

    /**
     * Siembra el labelKey BASE de una entidad ($logicalName null) o de uno
     * de sus campos/relaciones ($logicalName con el nombre logico) al
     * crearla, singular o plural - misma convencion que Http\Labels
     * documenta ('EntityName' / 'EntityName.plural' / 'EntityName.field').
     * $plural agrega el mismo sufijo '.plural' a cualquiera de los dos
     * casos ('EntityName.plural' / 'EntityName.field.plural') - el
     * segundo todavia sin ningun Http\Labels::fieldPlural() que lo
     * resuelva (B029), a proposito: esto siembra la fila para
     * cuando haga falta, sin inventar un consumidor que no existe.
     *
     * Interno a proposito, no un metodo de edicion: a pedido explicito de
     * Cristian, TODO lo relacionado a etiquetas queda centralizado en la
     * entidad Label (entities/Label) - este motor no ofrece, en ninguna
     * otra pantalla de administracion, una forma paralela de cambiar una
     * etiqueta ya puesta. Una vez creada la fila, modificarla es trabajo
     * del CRUD generico de Label, como cualquier otro dato.
     *
     * Un $label vacio (o solo espacios) no hace nada - createEntity()/
     * addField() lo pasan siempre, "Nombre"/"Nombre en plural" son
     * opcionales en los dos formularios. `upsert()` (no un INSERT liso) es
     * igual necesario acá: un labelKey puede coincidir con uno
     * soft-deleted por separado desde Label (`uq_label_key_locale` no
     * incluye `deleted`), y sembrar la base no debe chocar contra esa fila
     * ni duplicarla.
     */
    private function setLabel(string $entityName, ?string $logicalName, string $label, bool $plural = false): void
    {
        $label = trim($label);
        if ($label === '') {
            return;
        }

        $key = $logicalName === null ? $entityName : $entityName . '.' . $logicalName;
        if ($plural) {
            $key .= '.plural';
        }

        $this->labels->upsert($this->ids->generate(), $key, $this->defaultLocale, $label);
    }

    /**
     * Shared DDL-first field provisioning: runs the ALTER TABLE, verifies
     * it against information_schema, then writes field_definition - in
     * that order, on purpose (see the comment this method was
     * extracted from). addField() is the public, validated entry point
     * for an administrator adding an ordinary field; createRelation()
     * also calls this directly to provision a relation's FK
     * column, which needs FieldType::Id - a type addField() itself
     * refuses via UNSUPPORTED_FIELD_TYPES. That gate exists for
     * admin-chosen field types on the public path, not for the FK
     * columns this class generates internally for a relation.
     *
     * Every check addField() already runs before reaching this point
     * (entity exists, is customizable, no logical/physical name
     * collision) is assumed to already have happened - this method does
     * no validation of its own beyond what SchemaGatewayInterface itself
     * enforces via addColumn()/verifyColumn().
     *
     * @return string The new field's id.
     */
    /**
     * Rechaza un nombre lógico ya tomado en la entidad, sea por un campo
     * vigente o por uno borrado. El borrado es lógico y la clave única de
     * la tabla de campos cuenta también las filas borradas: sin este
     * chequeo previo, el choque aparecía recién en el INSERT, después de
     * que el ALTER TABLE ya hubiera dejado una columna sin campo.
     */
    private function assertLogicalNameFree(string $entityDefinitionId, string $entityName, string $logicalName): void
    {
        if ($this->schema->fieldExists($entityDefinitionId, $logicalName)) {
            throw new \LogicException(sprintf('El campo "%s" ya existe en "%s".', $logicalName, $entityName));
        }

        if ($this->schema->deletedFieldExists($entityDefinitionId, $logicalName)) {
            throw new \LogicException(sprintf(
                'Ya existió un campo "%s" en "%s" y fue borrado: un nombre de campo borrado no se puede '
                . 'volver a usar. Elige otro nombre lógico.',
                $logicalName,
                $entityName,
            ));
        }
    }

    private function provisionField(
        string $entityName,
        string $logicalName,
        string $columnName,
        FieldType $type,
        bool $nullable,
        ?string $defaultValue,
        bool $isPersonalData,
        ?FieldFormat $format = null,
        ?LinkTemplate $linkTemplate = null,
        ?string $validationPattern = null,
        ?string $helpText = null,
        ?DatePrecision $datePrecision = null,
        array $matrixColumns = [],
        bool $matrixActions = false,
    ): string {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        if (!$entity['isCustomizable']) {
            throw new \LogicException(sprintf(
                '"%s" no acepta campos nuevos por ahora - la personalización está deshabilitada. '
                . 'Un administrador puede volver a habilitarla desde /admin/schema.',
                $entityName,
            ));
        }

        $this->assertLogicalNameFree($entity['id'], $entityName, $logicalName);

        // Chequeo aparte de fieldExists(): ese busca por NOMBRE LOGICO en
        // field_definition, este busca la COLUMNA FISICA directo contra
        // information_schema (describeColumns(), la misma fuente que ya
        // usa verifyColumn() despues del DDL) - las dos cosas pueden
        // divergir. Dos campos lógicos distintos pueden apuntar por error
        // a la misma columna física (este caso), o una columna física
        // puede existir sin que field_definition la conozca (un resabio de
        // antes de que addField() corriera el DDL primero). Sin este
        // chequeo, el error de MySQL ("Duplicate column name") llegaba
        // crudo hasta el usuario en vez de un mensaje que explique qué
        // pasó.
        if (isset($this->schema->describeColumns($entity['tableName'])[$columnName])) {
            throw new \LogicException(sprintf(
                'La columna física "%s" ya existe en la tabla de "%s" - probablemente de otro campo. '
                . 'Elige un nombre de columna distinto.',
                $columnName,
                $entityName,
            ));
        }

        $fieldId = $this->ids->generate();

        // DDL primero, metadata despues - a proposito, en ese orden. Antes
        // era al reves, y un ALTER TABLE que fallara (el error 1101 de mas
        // arriba, o cualquier otro) dejaba una fila en field_definition sin
        // columna fisica atras: is_ready se queda en 0, pero fieldExists()
        // no distingue eso de un campo real, asi que bloqueaba cualquier
        // reintento con el mismo nombre para siempre, sin forma de
        // recuperarse salvo borrar la fila a mano. Corriendo addColumn()
        // primero, una falla de DDL no deja ningun rastro en field_definition
        // - todo o nada, el mismo criterio que ya usa RowMapper::toColumns()
        // y applyComputedFields() para las escrituras de negocio.
        $this->schema->addColumn($entity['tableName'], $columnName, $type, $nullable, $defaultValue);

        $this->verifyColumn($entity['tableName'], $columnName, $nullable);

        $this->schema->insertFieldDefinition(
            $fieldId,
            $entity['id'],
            $logicalName,
            $columnName,
            $type,
            $nullable,
            $defaultValue,
            $isPersonalData,
            $format,
            $linkTemplate,
            $validationPattern,
            $helpText,
            $datePrecision,
            $matrixColumns,
            $matrixActions,
        );

        $this->schema->markFieldReady($fieldId);

        // Bug fix: un campo nuevo (via addField() o el FK que
        // createRelation() provisiona) cambia lo que EntityMeta trae para
        // $entityName - sin invalidar, un get()/has() posterior en el mismo
        // request/test seguia viendo la version de ANTES de este campo.
        $this->entities->invalidate();

        return $fieldId;
    }

    /**
     * Declares a One-to-Many/Many-to-One relationship between two
     * entities, naming it the way EspoCRM's Entity Manager does for the
     * same concept (https://docs.espocrm.com/administration/entity-manager/#relationships).
     * $manyEntity is the side that gets the FK column (e.g. 'Contact' in
     * "Account tiene muchos Contact"); $oneEntity is la side referenced
     * by it ('Account') - pueden ser la MISMA entidad (self-relation,
     * B005: p. ej. 'Categoria' BelongsTo 'Categoria' como "padre"/"hijos"),
     * y ya no hace falta que sea la primera relacion entre ese par -
     * B005 tambien saco esa restriccion ("el caso simple primero") que
     * regia hasta aca. Deliberately administer-only for now: this
     * creates the FK field and the metadata that lets related()
     * and a future picker/panel UI resolve the relation, but builds no
     * picker or panel of its own yet.
     *
     * Reuses provisionField() directly - the exact DDL-first machinery
     * addField() itself uses - with FieldType::Id, which addField()'s own
     * public gate refuses (that type is normally reserved for the
     * synthesized primary key). The FK field's logical name always
     * follows "{belongsToRelationName}Id", the same string convention
     * SymfonyFormulaEvaluator::resolveRelated() already relies on for
     * code-defined BelongsTo relations - so related() works
     * identically for a relation created here, with no change to the
     * evaluator.
     */
    public function createRelation(
        string $manyEntity,
        string $oneEntity,
        string $belongsToRelationName,
        string $hasManyRelationName,
        string $fkColumnName,
    ): void {
        if (!$this->entities->has($manyEntity)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $manyEntity));
        }

        if (!$this->entities->has($oneEntity)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $oneEntity));
        }

        if (trim($belongsToRelationName) === '' || trim($hasManyRelationName) === '') {
            throw new \InvalidArgumentException('Los dos nombres de relación son obligatorios.');
        }

        // B005: en una self-relation ($manyEntity === $oneEntity) los dos
        // RelationDefinition que esta fila termina generando
        // (CompositeEntityMetaProvider::buildAll()) caen sobre la MISMA
        // entidad - si además compartieran nombre, colisionarían en
        // silencio (EntityMeta::relation() se queda con el primero que
        // encuentra). Esta es la única forma en la que un choque de
        // nombres podía pasar desapercibido: contra cualquier OTRA
        // entidad, los dos chequeos de más abajo (uno por lado) ya lo
        // habrían detectado.
        if ($manyEntity === $oneEntity && $belongsToRelationName === $hasManyRelationName) {
            throw new \LogicException(sprintf(
                'Los dos nombres de relación no pueden ser iguales en una self-relation de "%s".',
                $manyEntity,
            ));
        }

        $manyMeta = $this->entities->get($manyEntity);
        $oneMeta = $this->entities->get($oneEntity);

        if ($manyMeta->relation($belongsToRelationName) !== null || $manyMeta->fieldByLogicalName($belongsToRelationName) !== null) {
            throw new \LogicException(sprintf(
                '"%s" ya tiene un campo o relación llamado "%s".',
                $manyEntity,
                $belongsToRelationName,
            ));
        }

        if ($oneMeta->relation($hasManyRelationName) !== null || $oneMeta->fieldByLogicalName($hasManyRelationName) !== null) {
            throw new \LogicException(sprintf(
                '"%s" ya tiene un campo o relación llamado "%s".',
                $oneEntity,
                $hasManyRelationName,
            ));
        }

        // provisionField() hace su propio chequeo de colisión lógica/física
        // (fieldExists() + describeColumns()) sobre "{belongsToRelationName}Id"
        // y $fkColumnName - no hace falta repetirlo acá.
        $this->provisionField(
            $manyEntity,
            $belongsToRelationName . 'Id',
            $fkColumnName,
            FieldType::Id,
            nullable: true,
            defaultValue: null,
            isPersonalData: false,
        );

        $this->relations->insert(
            $this->ids->generate(),
            $manyEntity,
            $oneEntity,
            $belongsToRelationName,
            $hasManyRelationName,
            $fkColumnName,
        );

        // Bug fix: provisionField() de mas arriba ya invalido por el
        // campo FK, pero la relacion en si (lo que agrega esta llamada) es
        // otra pieza de lo que all() arma - invalidar de nuevo aca es barato
        // (invalidate() es idempotente) y hace que la garantia no dependa
        // del orden interno de este metodo.
        $this->entities->invalidate();
    }

    /**
     * B005: declares a One-to-One relationship between two entities -
     * mismo mecanismo fisico que createRelation() (una columna FK
     * provisionada por provisionField() en el lado "muchos"), mas una
     * SEGUNDA alteracion (SchemaGatewayInterface::addUniqueKey()) sobre esa
     * misma columna: es la restriccion UNIQUE, no el nombre del metodo, lo
     * que hace que esta relacion sea de verdad Uno a Uno en vez de Uno a
     * Muchos - a nivel de base y de CompositeEntityMetaProvider, el lado
     * "muchos" sigue siendo un BelongsTo comun (misma columna, mismo
     * formulario de edicion, mismo picker - Cristian no pidio nada distinto
     * para ese lado). El lado reciproco recibe RelationType::HasOne en vez
     * de HasMany, y se muestra como campo simple (no como el panel de
     * "registros relacionados") - decision de Cristian, ver
     * B005.
     *
     * $manyEntity/$oneEntity/$belongsToRelationName/$hasOneRelationName/
     * $fkColumnName tienen exactamente el mismo significado que en
     * createRelation() ("muchos" = quien tiene la columna fisica); mismos
     * guardas (entidades existentes, nombres no vacios, choque de nombre
     * propio o con un campo existente en cualquiera de los dos lados,
     * choque de nombres en una self-relation). No hay guarda extra para
     * self-relation especifico de OneToOne: el mismo guarda de
     * createRelation() (nombres distintos cuando $manyEntity === $oneEntity)
     * ya cubre el caso, y una self-relation Uno a Uno no tiene ningun
     * problema de columnas colisionando (a diferencia de ManyToMany) porque
     * sigue siendo una sola columna FK, igual que su equivalente Uno a
     * Muchos.
     */
    public function createOneToOneRelation(
        string $manyEntity,
        string $oneEntity,
        string $belongsToRelationName,
        string $hasOneRelationName,
        string $fkColumnName,
    ): void {
        if (!$this->entities->has($manyEntity)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $manyEntity));
        }

        if (!$this->entities->has($oneEntity)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $oneEntity));
        }

        if (trim($belongsToRelationName) === '' || trim($hasOneRelationName) === '') {
            throw new \InvalidArgumentException('Los dos nombres de relación son obligatorios.');
        }

        // Mismo motivo que el guarda equivalente en createRelation(): en
        // una self-relation los dos RelationDefinition que esta fila
        // termina generando (CompositeEntityMetaProvider::buildAll()) caen
        // sobre la MISMA entidad.
        if ($manyEntity === $oneEntity && $belongsToRelationName === $hasOneRelationName) {
            throw new \LogicException(sprintf(
                'Los dos nombres de relación no pueden ser iguales en una self-relation de "%s".',
                $manyEntity,
            ));
        }

        $manyMeta = $this->entities->get($manyEntity);
        $oneMeta = $this->entities->get($oneEntity);

        if ($manyMeta->relation($belongsToRelationName) !== null || $manyMeta->fieldByLogicalName($belongsToRelationName) !== null) {
            throw new \LogicException(sprintf(
                '"%s" ya tiene un campo o relación llamado "%s".',
                $manyEntity,
                $belongsToRelationName,
            ));
        }

        if ($oneMeta->relation($hasOneRelationName) !== null || $oneMeta->fieldByLogicalName($hasOneRelationName) !== null) {
            throw new \LogicException(sprintf(
                '"%s" ya tiene un campo o relación llamado "%s".',
                $oneEntity,
                $hasOneRelationName,
            ));
        }

        // provisionField() hace su propio chequeo de colisión lógica/física
        // sobre "{belongsToRelationName}Id" y $fkColumnName - no hace falta
        // repetirlo acá.
        $this->provisionField(
            $manyEntity,
            $belongsToRelationName . 'Id',
            $fkColumnName,
            FieldType::Id,
            nullable: true,
            defaultValue: null,
            isPersonalData: false,
        );

        // La UNIQUE va DESPUES de provisionField() a proposito, nunca
        // antes: si esta linea fallara (una condicion de carrera
        // imposible hoy, la columna recien se creo y esta vacia, pero
        // "todo o nada" es el mismo criterio que ya usa provisionField()
        // internamente), la columna FK queda como un BelongsTo comun sin
        // fila en xplaya_relation_definition todavia - inconsistente, pero
        // recuperable borrando el campo a mano, nunca una relacion a medio
        // registrar con una restriccion de base que no coincide con lo que
        // el motor cree que existe.
        $manyEntityRow = $this->schema->findEntityDefinitionByName($manyEntity)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $manyEntity));
        $this->schema->addUniqueKey($manyEntityRow['tableName'], $fkColumnName);

        $this->relations->insertOneToOne(
            $this->ids->generate(),
            $manyEntity,
            $oneEntity,
            $belongsToRelationName,
            $hasOneRelationName,
            $fkColumnName,
        );

        $this->entities->invalidate();
    }

    /**
     * B004: declares a Many-to-Many relationship between two entities,
     * self-service end to end - unlike createRelation() (which reuses an FK
     * column addField()/provisionField() already knows how to provision),
     * this also runs the CREATE TABLE for a brand-new dedicated junction
     * table (Q1's approved scope: "crear la tabla puente también").
     * $entityA/$relationNameOnA and $entityB/$relationNameOnB are
     * symmetric - there is no "many"/"one" side in a ManyToMany, so each
     * entity simply gets its own relation name pointing at the other,
     * exactly the shape relateViaJunction() already reads for the
     * hardcoded ManyToMany relations (Task.teams, User.roles, etc.). Those
     * existing relations are untouched by this method: it only ever writes
     * a NEW row, and RelationDefinition::$isManaged (set true only for a
     * row this method or createRelation() writes) is what keeps this
     * capability from ever reaching into a system table an existing screen
     * already owns - see that property's docblock.
     *
     * Same restrictions as createRelation(), applied to the unordered pair:
     * no name collision with an existing field or relation on either side
     * (B005: a second relation between the same pair is allowed now - see
     * createRelation()'s own docblock for why). A self-relation
     * ($entityA === $entityB) is no longer rejected by this method
     * directly, but still ends up rejected a few lines down - see the
     * $columnA === $columnB guard's docblock for why a ManyToMany
     * self-relation specifically isn't supported yet. $viaTable is
     * always a brand-new table (there is no "declare over an existing
     * junction table" mode in this round, per Q1) - its two columns are
     * never admin-chosen, they follow JunctionNaming::columnFor() exactly
     * the same way the read path (DataAccess::relate() ->
     * relateViaJunction() -> its own private junctionColumnFor(), the same
     * function) already derives them, so the two sides can never disagree
     * on where a pair actually lives.
     */
    public function createManyToManyRelation(
        string $entityA,
        string $relationNameOnA,
        string $entityB,
        string $relationNameOnB,
        string $viaTable,
    ): void {
        if (!$this->entities->has($entityA)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $entityA));
        }

        if (!$this->entities->has($entityB)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $entityB));
        }

        if (trim($relationNameOnA) === '' || trim($relationNameOnB) === '') {
            throw new \InvalidArgumentException('Los dos nombres de relación son obligatorios.');
        }

        if (trim($viaTable) === '') {
            throw new \InvalidArgumentException('El nombre de la tabla puente es obligatorio.');
        }

        // B005: mismo motivo que en createRelation() - en una self-relation
        // ($entityA === $entityB) los dos RelationDefinition de esta fila
        // caen sobre la misma entidad, así que no pueden compartir nombre.
        if ($entityA === $entityB && $relationNameOnA === $relationNameOnB) {
            throw new \LogicException(sprintf(
                'Los dos nombres de relación no pueden ser iguales en una self-relation de "%s".',
                $entityA,
            ));
        }

        // 'entity_team' es la tabla puente generica que ya usa la relacion
        // "teams" de cualquier entidad (entity_type/entity_id/team_id) -
        // reservada para ese unico mecanismo, nunca disponible para una
        // relacion Muchos a Muchos nueva. createJunctionTable() de mas
        // abajo fallaria igual (la tabla ya existe), pero con un
        // PDOException crudo en vez de este mensaje.
        if ($viaTable === 'entity_team') {
            throw new \InvalidArgumentException(
                '"entity_team" es una tabla reservada del motor (la relación genérica "teams") - '
                . 'elige otro nombre para la tabla puente.',
            );
        }

        $metaA = $this->entities->get($entityA);
        $metaB = $this->entities->get($entityB);

        if ($metaA->relation($relationNameOnA) !== null || $metaA->fieldByLogicalName($relationNameOnA) !== null) {
            throw new \LogicException(sprintf(
                '"%s" ya tiene un campo o relación llamado "%s".',
                $entityA,
                $relationNameOnA,
            ));
        }

        if ($metaB->relation($relationNameOnB) !== null || $metaB->fieldByLogicalName($relationNameOnB) !== null) {
            throw new \LogicException(sprintf(
                '"%s" ya tiene un campo o relación llamado "%s".',
                $entityB,
                $relationNameOnB,
            ));
        }

        $columnA = JunctionNaming::columnFor($entityA);
        $columnB = JunctionNaming::columnFor($entityB);

        // B005: esto SÍ puede pasar ahora que una self-relation
        // ($entityA === $entityB) ya no se rechaza más arriba -
        // JunctionNaming::columnFor() deriva el nombre de columna SOLO del
        // nombre de entidad, nunca del nombre de relación, así que las dos
        // columnas de una self-relation Muchos a Muchos siempre colisionan
        // (p. ej. 'articulo_id' y 'articulo_id') y la tabla puente
        // resultante no podría distinguir un lado del otro. Arreglar esto
        // de raíz - derivar las columnas del NOMBRE DE RELACIÓN en vez de
        // del nombre de entidad para este caso, y hacer que
        // relateViaJunction()/attachManyToMany()/detachManyToMany() sepan
        // cuál usar por relación en vez de por tipo de entidad - queda
        // fuera de esta ronda (ver B005): la self-relation Uno a
        // Muchos/Muchos a Uno (createRelation(), más arriba en este mismo
        // archivo) sí quedó resuelta del todo. Sigue protegiendo, de paso,
        // contra un futuro cambio de JunctionNaming que hiciera colisionar
        // dos nombres de entidad distintos sin que nadie lo note acá.
        if ($columnA === $columnB) {
            throw new \LogicException(
                $entityA === $entityB
                    ? 'Una self-relation Muchos a Muchos todavía no está soportada (las dos columnas de la '
                        . 'tabla puente colisionarían) - prueba Uno a Muchos/Muchos a Uno en su lugar.'
                    : 'Las dos columnas de la tabla puente no pueden llamarse igual.',
            );
        }

        // DDL primero, metadata despues - mismo orden que createEntity()/
        // provisionField() ya siguen, y por el mismo motivo: una CREATE
        // TABLE que falla no debe dejar una fila de
        // xplaya_relation_definition huerfana apuntando a una tabla que
        // nunca llegó a existir.
        $this->schema->createJunctionTable($viaTable, $columnA, $columnB);
        $this->verifyJunctionTable($viaTable, $columnA, $columnB);

        $this->relations->insertManyToMany(
            $this->ids->generate(),
            $entityA,
            $relationNameOnA,
            $entityB,
            $relationNameOnB,
            $viaTable,
        );

        $this->entities->invalidate();
    }

    /**
     * "Expand": creates the new field alongside the old one (instant - it
     * is a plain nullable ADD COLUMN) and kicks off the backfill as an
     * async job. Returns the job id; the caller polls it
     * (there is no UI) and, once it reaches `applied`, calls
     * contractFieldTypeChange() - a separate, deliberate step, never
     * automatic - la contracción siempre la confirma un administrador.
     *
     * The whole call is wrapped in a real Symfony Lock: two
     * administrators on the same instance cannot both be mid-way through a
     * schema change at once. If the lock is already held, this throws
     * immediately rather than waiting - the caller is expected to retry,
     * not to block a request.
     */
    public function changeFieldType(
        string $entityName,
        string $oldLogicalName,
        string $newLogicalName,
        string $newColumnName,
        FieldType $newType,
    ): string {
        if (!$this->lock->acquire(self::LOCK_RESOURCE, self::LOCK_TTL_SECONDS)) {
            throw new \RuntimeException(
                'Another schema operation is already in progress on this instance - retry shortly.',
            );
        }

        try {
            return $this->doChangeFieldType($entityName, $oldLogicalName, $newLogicalName, $newColumnName, $newType);
        } finally {
            $this->lock->release(self::LOCK_RESOURCE);
        }
    }

    private function doChangeFieldType(
        string $entityName,
        string $oldLogicalName,
        string $newLogicalName,
        string $newColumnName,
        FieldType $newType,
    ): string {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        $oldField = $this->schema->findFieldDefinition($entity['id'], $oldLogicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $oldLogicalName, $entityName));

        if ($oldField['deprecated']) {
            throw new \LogicException(sprintf(
                'Field "%s" on "%s" is already deprecated - its type cannot be changed again.',
                $oldLogicalName,
                $entityName,
            ));
        }

        $oldType = FieldType::from($oldField['type']);
        $allowedTargets = self::SUPPORTED_TYPE_TRANSITIONS[$oldType->name] ?? [];
        if (!in_array($newType, $allowedTargets, true)) {
            throw new \InvalidArgumentException(sprintf(
                'FieldType::%s -> FieldType::%s is not a supported conversion in this phase. '
                . 'Only conversions where CAST() cannot fail or lose data ambiguously are allowed.',
                $oldType->name,
                $newType->name,
            ));
        }

        $this->assertLogicalNameFree($entity['id'], $entityName, $newLogicalName);

        // The new field is always nullable while it is being backfilled -
        // a NOT NULL result is future work, same restraint
        // addField() already takes with unsupported field types.
        $newFieldId = $this->ids->generate();
        $this->schema->insertFieldDefinition(
            $newFieldId,
            $entity['id'],
            $newLogicalName,
            $newColumnName,
            $newType,
            nullable: true,
            defaultValue: null,
            isPersonalData: false,
        );
        $this->schema->addColumn($entity['tableName'], $newColumnName, $newType, nullable: true, defaultValue: null);
        $this->verifyColumn($entity['tableName'], $newColumnName, expectedNullable: true);

        $rowsTotal = $this->schema->countRows($entity['tableName']);

        $jobId = $this->ids->generate();
        $this->schema->insertSchemaJob($jobId, $entity['id'], $oldField['id'], $newFieldId, $rowsTotal);

        $this->dispatcher->dispatchBackfillBatch($jobId);

        return $jobId;
    }

    /**
     * The subset of FieldType a field of type $from is allowed to become
     * via changeFieldType() (B008) - exposes
     * SUPPORTED_TYPE_TRANSITIONS so the web form can only ever offer a
     * target type doChangeFieldType() will actually accept, instead of
     * failing after a full form submission. Empty for a type with no
     * supported conversion yet (String, Text, Enum, Id) - the UI treats
     * that the same way it treats a deprecated field: shown, no form.
     *
     * @return list<FieldType>
     */
    public function allowedTypeTransitions(FieldType $from): array
    {
        return self::SUPPORTED_TYPE_TRANSITIONS[$from->name] ?? [];
    }

    /**
     * Whether this entity has a row in xplaya_entity_definition - i.e.
     * whether addField()/changeFieldType() can ever succeed on it. True
     * for anything createEntity() made from scratch, and also for a
     * hand-written entity (Account, Contact, Task, User, Team,
     * Role - EntityRegistry) an administrator opened up with
     * enableCustomization(). The Http layer uses this to explain the
     * "No entity named ... exists" exception BEFORE a request hits it,
     * instead of only after a full form submission.
     */
    public function isManaged(string $entityName): bool
    {
        return $this->schema->findEntityDefinitionByName($entityName) !== null;
    }

    /** null when not managed at all - distinct from false. */
    public function isCustomizable(string $entityName): ?bool
    {
        return $this->schema->findEntityDefinitionByName($entityName)['isCustomizable'] ?? null;
    }

    /**
     * null para una entidad sin fila en entity_definition (de código,
     * nunca personalizada) - mismo criterio que isCustomizable(). Para una
     * entidad de código el valor real lo decide
     * EntityDefinition::editableByDefault() en la clase, no esta fila; ver
     * el docblock de setEditableByDefault().
     */
    public function isEditableByDefault(string $entityName): ?bool
    {
        return $this->schema->findEntityDefinitionByName($entityName)['editableByDefault'] ?? null;
    }

    /**
     * Whether $name is defined in code (EntityRegistry - Account, Contact,
     * Task, User, Team, Role, or anything a client bundle tags) - if so,
     * deleteEntity() always refuses it, whether or not it was ever opened
     * for customization. Exposed so the UI can hide the "Borrar entidad"
     * button instead of only failing after a click.
     */
    public function isCodeDefined(string $name): bool
    {
        return $this->codeEntities->has($name);
    }

    /**
     * Entities the system itself needs (seeded with the installation):
     * they can be customized but never deleted.
     */
    public function isSystemEntity(string $name): bool
    {
        return $this->codeEntities->has($name) || $name === 'Moneda';
    }

    /**
     * Soft-deletes an entity (CLAUDE.md regla 9, nunca DROP
     * TABLE). Nunca sobre una entidad de EntityRegistry (Account, Contact,
     * Task, User, Team, Role, ni ninguna de un bundle cliente) - existe en
     * código, "borrarla" de la base no la haría desaparecer y sí dejaría
     * setCustomizable()/addField() en un estado inconsistente. Solo una
     * entidad creada de una con createEntity() puede pasar por acá.
     *
     * Deliberadamente sin cascada (decisión de Cristian): una
     * relación que todavía apunte a esta entidad NO se toca - queda
     * huérfana a propósito. EntityMetaProviderInterface deja de conocer
     * esta entidad de una (has()/get() la tratan como inexistente,
     * exactamente igual que si nunca hubiera existido - todo lo que ya
     * dependía de eso, como el 404 de EntityDetailPageController, sigue
     * funcionando sin cambiar una línea), así que cualquier ruta directa a
     * ella (/entities/{nombre}/..., el ítem de menú que
     * MenuGatewayInterface::appendEntityItem() le agregó)
     * devuelve 404 desde ahora. Un registro de OTRA entidad que la
     * referenciaba por una relación BelongsTo sigue mostrando el id crudo
     * en vez del valor resuelto - EntityCreatePageController/
     * EntityEditPageController::relationLabels() y
     * EntityDetailPageController::relatedSections() ya degradan así, sin
     * cambiar una línea, porque UnknownEntityException extiende
     * AccessException.
     */
    public function deleteEntity(string $name): void
    {
        if ($this->isSystemEntity($name)) {
            throw new \LogicException(sprintf(
                '"%s" está definida en código (EntityRegistry) - no se puede borrar. '
                . 'Como mucho, deshabilita su personalización con setCustomizable(false).',
                $name,
            ));
        }

        $entity = $this->schema->findEntityDefinitionByName($name)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $name));

        $this->schema->deleteEntityDefinition($entity['id']);

        $this->entities->invalidate();
    }

    /**
     * Soft-deletes a field (regla 9) - el nombre lógico y el tipo
     * son inmutables (regla 11), pero el campo entero se puede quitar. La
     * columna física y sus datos quedan intactos; el campo simplemente
     * deja de existir para EntityMeta (las mismas consultas que ya filtran
     * `deleted = 0`, igual que markFieldDeprecated() pero un paso más
     * allá - un campo deprecated sigue apareciendo en /admin/schema, uno
     * borrado no).
     *
     * Funciona igual sobre la columna FK que createRelation() provisionó
     * para una relación todavía activa - sin bloquear ni tocar la fila de
     * xplaya_relation_definition (decisión de Cristian):
     * EntityDetailPageController::relatedSections() ya atrapa el
     * InvalidArgumentException que eso produce (EntityMeta::columnFor() de
     * un campo que ya no existe) y omite la sección en vez de romper la
     * página.
     */
    public function deleteField(string $entityName, string $logicalName): void
    {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        $field = $this->schema->findFieldDefinition($entity['id'], $logicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $logicalName, $entityName));

        $this->schema->deleteFieldDefinition($field['id']);
        $this->dropDependenciesOf($entityName, $logicalName);

        $this->entities->invalidate();
    }

    /**
     * Changes the things a field may still change after creation - default
     * value, isPersonalData, and nullability in either direction. Regla 11
     * (nombre lógico y tipo inmutables) is why this is everything: renaming
     * or retyping needs changeFieldType()'s expand-and-contract, never a
     * plain UPDATE.
     *
     * Nullability moves both ways, but asymmetrically:
     * - $relaxToNullable (NOT NULL -> nullable) is always safe - no row can
     *   ever violate a constraint that is going away - so it just runs.
     * - $requireNotNull (nullable -> NOT NULL) is the direction that used
     *   to not exist at all, precisely because an existing NULL row would
     *   violate the constraint the moment the ALTER runs. Rather than let
     *   MariaDB improvise (fail outright in strict mode, or silently coerce
     *   NULL into an implicit '' / 0 otherwise - the same silent-coercion
     *   failure mode addField() already refuses to allow), this backfills
     *   every existing NULL to $newDefaultValue FIRST, explicitly, and only
     *   then tightens the column. $newDefaultValue is therefore mandatory
     *   whenever $requireNotNull actually has something to do.
     * If both flags are given at once, $requireNotNull wins - going from
     * NOT NULL to nullable and asking to require NOT NULL in the same call
     * doesn't happen in practice (the UI only ever shows one checkbox,
     * whichever direction the field is currently NOT already in), but
     * "end up NOT NULL" is the least surprising resolution.
     * A field that is already in the requested state ignores the
     * corresponding flag silently (already achieved, not an error) - the
     * form that calls this never even shows the checkbox for the direction
     * a field is already in, so this only matters for a caller outside the
     * UI.
     *
     * $requireNotNull is rejected outright for FieldType::Enum: neither the
     * column's DEFAULT nor the backfill below goes through
     * RowMapper::assertEnumValue(), so either could leave a value that
     * isn't (and never will be) in the field's catalog. An administered
     * Enum stays always nullable, in creation (addField()) and here alike.
     *
     * modifyColumn() only runs when nullable or the default value actually
     * change - an ALTER TABLE ... MODIFY COLUMN is not the free operation
     * addColumn()'s ALGORITHM=INSTANT is, so a no-op edit (only
     * isPersonalData changing, say) never touches the table at all.
     *
     * @return int How many existing NULL rows were backfilled to tighten
     *             the column - always 0 unless this call is the one that
     *             newly requires NOT NULL.
     */
    public function editField(
        string $entityName,
        string $logicalName,
        ?string $newDefaultValue,
        bool $isPersonalData,
        bool $relaxToNullable,
        bool $requireNotNull = false,
        ?string $helpText = null,
    ): int {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        $field = $this->schema->findFieldDefinition($entity['id'], $logicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $logicalName, $entityName));

        if ($field['deprecated']) {
            throw new \LogicException(sprintf(
                'Field "%s" on "%s" is deprecated - it cannot be edited.',
                $logicalName,
                $entityName,
            ));
        }

        $type = FieldType::from($field['type']);

        if ($type === FieldType::Text && $newDefaultValue !== null) {
            throw new \InvalidArgumentException(
                'Un campo "Texto largo" no puede tener un valor por defecto: MySQL/MariaDB no '
                . 'admite DEFAULT (salvo NULL) en columnas TEXT.',
            );
        }

        if ($type === FieldType::Enum && $field['nullable'] && $requireNotNull) {
            // Mismo motivo que addField() ya bloquea NOT NULL/defaultValue
            // al crear un Enum administrado: ni el DEFAULT de la
            // columna ni el backfill de abajo pasan por
            // RowMapper::assertEnumValue() - podrían dejar un valor que no
            // está, ni va a estar nunca, en el catálogo. Un Enum
            // administrado queda siempre anulable, en la creación y acá.
            throw new \InvalidArgumentException(
                'Un campo "Lista" no se puede marcar obligatorio: su valor por defecto no se valida '
                . 'contra el catálogo de valores cargado, así que queda siempre anulable.',
            );
        }

        $nullable = $field['nullable']
            ? !$requireNotNull
            : $relaxToNullable;

        if (!$nullable && $newDefaultValue === null) {
            throw new \InvalidArgumentException(
                'A NOT NULL field needs an explicit default - MariaDB fills silence with implicit '
                . 'values (empty string, zero) instead of stopping you.',
            );
        }

        $backfilled = 0;

        if ($field['nullable'] && !$nullable) {
            // $newDefaultValue no puede ser null acá - ya se rechazó arriba.
            $backfilled = $this->schema->backfillNullColumn($entity['tableName'], $field['columnName'], $newDefaultValue);
        }

        if ($nullable !== $field['nullable'] || $newDefaultValue !== $field['defaultValue']) {
            $this->schema->modifyColumn($entity['tableName'], $field['columnName'], $type, $nullable, $newDefaultValue);
        }

        // B044: mismo límite que addField() - texto puramente cosmético, sin
        // relación con el DDL de arriba, así que se valida acá sin afectar
        // nada de lo que $nullable/$newDefaultValue ya resolvieron.
        if ($helpText !== null && mb_strlen($helpText) > 500) {
            throw new \InvalidArgumentException('El texto de ayuda no puede superar los 500 caracteres.');
        }

        $this->schema->updateFieldDefinition($field['id'], $newDefaultValue, $isPersonalData, $nullable, $helpText);

        $this->entities->invalidate();

        return $backfilled;
    }

    /** Only sets the personal data mark: the rest of the definition stays as it is. */
    public function markPersonalData(string $entityName, string $logicalName): void
    {
        $entity = $this->schema->findEntityDefinitionByName($entityName);
        $field = $entity === null ? null : $this->schema->findFieldDefinition($entity['id'], $logicalName);
        if ($field === null || $field['deprecated']) {
            return;
        }
        foreach ($this->entities->get($entityName)->fields as $current) {
            if ($current->logicalName === $logicalName && !$current->isPersonalData) {
                $this->schema->updateFieldDefinition($field['id'], $field['defaultValue'], true, $field['nullable'], $current->helpText);
                $this->entities->invalidate();
            }
        }
    }

    /**
     * Marca un campo como "Requerido" o lo desmarca, con un
     * valor de respaldo opcional - una regla de NEGOCIO, deliberadamente
     * separada de $nullable/editField(): no corre ALTER TABLE, no toca
     * information_schema, y funciona sobre cualquier tipo/estado de
     * nullable, incluidos "Texto largo" y "Lista" (que nunca podrían tener
     * un DEFAULT real de columna - ver editField()/addField()). La hace
     * cumplir Access\RowMapper::toColumns() al guardar, así que cubre tanto
     * el formulario web como la API externa por igual.
     *
     * A propósito NO valida $requiredDefault contra FieldFormat ni contra
     * el catálogo de un Enum - es un respaldo de negocio para cuando no
     * llega dato, no un valor que el cliente esté mandando (mismo criterio
     * que decidió una columna `required_default` separada del
     * `default_value` ligado al DDL).
     */
    public function setFieldRequired(string $entityName, string $logicalName, bool $required, ?string $requiredDefault): void
    {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        $field = $this->schema->findFieldDefinition($entity['id'], $logicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $logicalName, $entityName));

        if ($field['deprecated']) {
            throw new \LogicException(sprintf(
                'Field "%s" on "%s" is deprecated - it cannot be edited.',
                $logicalName,
                $entityName,
            ));
        }

        $this->schema->updateFieldRequired($field['id'], $required, $requiredDefault);

        $this->entities->invalidate();
    }

    /**
     * Marca un campo como "solo lectura" para las personas y las
     * integraciones externas (o quita la marca): el formulario lo muestra sin
     * poder editarlo y un guardado externo que lo escriba se rechaza. Las
     * fórmulas y las reglas automáticas siguen pudiendo escribirlo. Metadata
     * pura, como setFieldRequired(): sin DDL, editable en cualquier momento.
     */
    /**
     * Settings of the numbering of an autonumber field: its prefix, how many
     * digits the number is padded to, and the number the next record gets.
     *
     * @return array{prefix: string, padLength: int, nextNumber: int}
     */
    public function autonumberSettings(string $entityName, string $logicalName): array
    {
        $this->assertAutonumberField($entityName, $logicalName);

        return $this->sequences?->find($entityName, $logicalName)
            ?? ['prefix' => '', 'padLength' => Autonumber::DEFAULT_PAD_LENGTH, 'nextNumber' => 1];
    }

    /**
     * Changes the numbering of an autonumber field: prefix, digits and the
     * number the next record gets (to continue from a number already used
     * elsewhere). Folios already issued are not rewritten, and a number that
     * is already taken is skipped when the record is saved, never repeated.
     * Metadata only: no DDL, editable at any time.
     */
    public function setAutonumber(string $entityName, string $logicalName, string $prefix, int $padLength, int $nextNumber): void
    {
        $this->assertAutonumberField($entityName, $logicalName);

        if (!Autonumber::isValidPrefix($prefix)) {
            throw new \InvalidArgumentException(sprintf('El prefijo admite letras, números y - _ . / (máximo %d caracteres).', Autonumber::MAX_PREFIX_LENGTH));
        }
        if ($padLength < 0 || $padLength > Autonumber::MAX_PAD_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Los dígitos del número van de 0 a %d.', Autonumber::MAX_PAD_LENGTH));
        }
        if ($nextNumber < 1) {
            throw new \InvalidArgumentException('El siguiente número debe ser 1 o mayor.');
        }

        if ($this->sequences->find($entityName, $logicalName) === null) {
            $this->sequences->create($entityName, $logicalName, $prefix, $padLength, $nextNumber);

            return;
        }

        $this->sequences->update($entityName, $logicalName, $prefix, $padLength, $nextNumber);
    }

    private function assertAutonumberField(string $entityName, string $logicalName): void
    {
        if ($this->sequences === null) {
            throw new \LogicException('La numeración automática no está disponible en esta instalación.');
        }

        $field = $this->entities->get($entityName)->fieldByLogicalName($logicalName);
        if ($field === null || $field->format !== FieldFormat::Autonumber) {
            throw new \LogicException(sprintf('"%s" no es un campo autonumérico de %s.', $logicalName, $entityName));
        }
    }

    /**
     * Changes the columns of a matrix field: adds columns, changes labels and
     * deletes columns. A column is known by its name, so keeping a name keeps
     * its data; a name that is no longer listed is deleted (its old values stay
     * in storage but the engine stops reading them), and a new name is added.
     * The type of a column that stays cannot change. For action buttons the
     * base columns are always kept, so $columns holds only the extra ones.
     *
     * @param list<MatrixColumn> $columns
     */
    public function setMatrixColumns(string $entityName, string $logicalName, array $columns): void
    {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        $field = $this->schema->findFieldDefinition($entity['id'], $logicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $logicalName, $entityName));

        if ($field['deprecated'] || $field['type'] !== FieldType::Matrix->value) {
            throw new \LogicException(sprintf('"%s" de "%s" no es una matriz que se pueda editar.', $logicalName, $entityName));
        }

        if ($field['matrixActions']) {
            $base = array_map(static fn (MatrixColumn $c): string => $c->name, MatrixColumn::actionBase());
            foreach ($columns as $column) {
                if (in_array($column->name, $base, true)) {
                    throw new \InvalidArgumentException(sprintf('La columna «%s» ya viene incluida en los botones de acción.', $column->name));
                }
            }
            $columns = [...MatrixColumn::actionBase(), ...$columns];
        }

        if ($columns === [] || count($columns) > MatrixColumn::MAX_COLUMNS) {
            throw new \InvalidArgumentException(sprintf('Una matriz lleva entre 1 y %d columnas.', MatrixColumn::MAX_COLUMNS));
        }

        $before = [];
        foreach ($field['matrixColumns'] as $column) {
            $before[$column->name] = $column;
        }
        foreach ($columns as $column) {
            if (isset($before[$column->name]) && $before[$column->name]->type !== $column->type) {
                throw new \InvalidArgumentException(sprintf('El tipo de la columna «%s» no se puede cambiar: agrega una columna nueva y borra esta.', $column->name));
            }
        }

        $this->schema->updateMatrixColumns($field['id'], $columns);
        $this->entities->invalidate();
    }

    public function setFieldReadOnly(string $entityName, string $logicalName, bool $readOnly): void
    {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        $field = $this->schema->findFieldDefinition($entity['id'], $logicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $logicalName, $entityName));

        if ($field['deprecated']) {
            throw new \LogicException(sprintf('Field "%s" on "%s" is deprecated - it cannot be edited.', $logicalName, $entityName));
        }

        $this->schema->updateFieldReadOnly($field['id'], $readOnly);

        $this->entities->invalidate();
    }

    /**
     * Shows a yes/no field as an off/on icon, or (null) as a checkbox again.
     * Presentation only: no DDL and no change to what is stored.
     */
    public function setFieldBoolIcon(string $entityName, string $logicalName, ?BoolIcon $icon): void
    {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        $field = $this->schema->findFieldDefinition($entity['id'], $logicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $logicalName, $entityName));

        if ($field['deprecated']) {
            throw new \LogicException(sprintf('Field "%s" on "%s" is deprecated - it cannot be edited.', $logicalName, $entityName));
        }

        if ($icon !== null && $field['type'] !== FieldType::Bool->value) {
            throw new \LogicException('Solo un campo Sí / No puede mostrarse como icono.');
        }

        $this->schema->updateFieldBoolIcon($field['id'], $icon);

        $this->entities->invalidate();
    }

    /**
     * Sets (or, with null/empty, removes) the expression that calculates the
     * default value of a NEW record's field - for example the open shift of
     * the person connected:
     * lookup('TurnoCaja', {assignedUserId: currentUser(), estado: 'abierto'}).
     * Pure metadata like setFieldRequired(): no DDL, editable at any time. The
     * expression is parsed here so a typo is found when it is saved, not the
     * first time someone opens the form.
     */
    public function setFieldDefaultExpression(string $entityName, string $logicalName, ?string $expression): void
    {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        $field = $this->schema->findFieldDefinition($entity['id'], $logicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $logicalName, $entityName));

        if ($field['deprecated']) {
            throw new \LogicException(sprintf('Field "%s" on "%s" is deprecated - it cannot be edited.', $logicalName, $entityName));
        }

        $expression = $expression === null ? null : trim($expression);
        if ($expression === '') {
            $expression = null;
        }

        if ($expression !== null) {
            if (mb_strlen($expression) > 500) {
                throw new \InvalidArgumentException('La expresión del valor por defecto no puede superar los 500 caracteres.');
            }

            if ($this->expressions === null) {
                throw new \LogicException('No expression evaluator is configured.');
            }

            try {
                $this->expressions->validateExpression($expression, $this->entities->get($entityName));
            } catch (FormulaException $e) {
                throw new \InvalidArgumentException($e->getMessage(), previous: $e);
            }
        }

        $this->schema->updateFieldDefaultExpression($field['id'], $expression);

        $this->entities->invalidate();
    }

    /**
     * Cambia o quita el patrón de validación de un campo de texto en
     * cualquier momento. Solo vale para lo que se guarde de ahí en
     * adelante: los registros ya guardados no se revisan. Se rechaza un
     * patrón que no compile como expresión regular, más de 255 caracteres
     * o un campo que no sea de texto.
     */
    public function setFieldValidationPattern(string $entityName, string $logicalName, ?string $pattern): void
    {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        $field = $this->schema->findFieldDefinition($entity['id'], $logicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $logicalName, $entityName));

        if ($field['deprecated']) {
            throw new \LogicException(sprintf('Field "%s" on "%s" is deprecated - it cannot be edited.', $logicalName, $entityName));
        }

        $pattern = $pattern === null ? null : trim($pattern);
        if ($pattern === '') {
            $pattern = null;
        }

        if ($pattern !== null) {
            if (!in_array(FieldType::from($field['type']), [FieldType::String, FieldType::Text], true)) {
                throw new \InvalidArgumentException('El patrón de validación solo aplica a campos de tipo "Texto corto" o "Texto largo".');
            }

            if (mb_strlen($pattern) > 255) {
                throw new \InvalidArgumentException('El patrón de validación no puede superar los 255 caracteres.');
            }

            if (@preg_match('#' . $pattern . '#u', '') === false) {
                throw new \InvalidArgumentException('El patrón de validación no es una expresión regular válida.');
            }
        }

        if ($pattern !== $field['validationPattern']) {
            $this->schema->updateFieldValidationPattern($field['id'], $pattern);
            $this->entities->invalidate();
        }
    }

    /**
     * Read-only lookup for the edit-field form - the only place
     * a field's raw default_value needs to reach outside this class,
     * since EntityMeta/FieldDefinition never carries it (nothing in the
     * engine reads it back - see FieldDefinition's docblock).
     *
     * @return array{id: string, logicalName: string, columnName: string, type: string, nullable: bool, isPersonalData: bool, deprecated: bool, defaultValue: ?string, required: bool, requiredDefault: ?string, helpText: ?string, validationPattern: ?string}
     */
    public function findFieldForEdit(string $entityName, string $logicalName): array
    {
        $entity = $this->schema->findEntityDefinitionByName($entityName)
            ?? throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));

        return $this->schema->findFieldDefinition($entity['id'], $logicalName)
            ?? throw new \LogicException(sprintf('No field "%s" on "%s".', $logicalName, $entityName));
    }

    /**
     * Catálogo de valores de un campo Lista (B007) para la pantalla
     * "Valores" - a diferencia de findFieldForEdit(), esto SÍ funciona
     * sobre un campo deprecated (de solo lectura, mismo criterio que
     * SchemaEditFieldPageController usa para mostrar el campo sin
     * formulario en vez de un 404).
     *
     * @return array<int, array{id: string, value: string, label: string, color: ?string}>
     */
    public function enumValuesForField(string $entityName, string $logicalName): array
    {
        $field = $this->resolveEnumField($entityName, $logicalName);

        return $this->enumValues->valuesForField($field['id']);
    }

    /**
     * Agrega un valor al catálogo de un campo Lista. $value es
     * INMUTABLE una vez creado (ver FieldEnumOption) - si hace falta
     * corregirlo, hay que borrarlo y cargar uno nuevo, lo que dejaría
     * cualquier fila que ya lo tenga guardado con un valor "huérfano" (se
     * sigue mostrando crudo, sin resolver a ninguna etiqueta, mismo
     * criterio que un campo deprecated) - por eso el formulario de "Valores"
     * autocompleta $value a partir de la etiqueta (mismo mecanismo que
     * "Nombre del campo" en el alta de campos) en vez de pedirlo como el
     * dato principal.
     */
    public function addEnumValue(string $entityName, string $logicalName, string $value, string $label, ?string $color = null): void
    {
        $field = $this->resolveEnumField($entityName, $logicalName);
        $this->assertEnumFieldEditable($field, $logicalName);

        $value = trim($value);
        $label = trim($label);

        if ($value === '' || $label === '') {
            throw new \InvalidArgumentException('El valor y la etiqueta son obligatorios.');
        }

        $color = EnumColor::normalize($color);

        $existing = $this->enumValues->valuesForField($field['id']);

        foreach ($existing as $row) {
            if ($row['value'] === $value) {
                throw new \LogicException(sprintf('El valor "%s" ya existe en este campo.', $value));
            }
        }

        $this->enumValues->insertValue($this->ids->generate(), $field['id'], $value, $label, count($existing), $color);

        // Bug fix (mismo patrón que setEntityFormula()/setDetailLayout()):
        // FieldDefinition::$enumOptions viaja dentro de EntityMeta - sin
        // invalidar, un get() posterior en el mismo request/test seguiría
        // sin ver el valor recién agregado.
        $this->entities->invalidate();
    }

    /**
     * Corrige la etiqueta de un valor ya cargado - nunca el valor en sí
     * (ver el docblock de addEnumValue()).
     */
    public function renameEnumValueLabel(string $entityName, string $logicalName, string $valueId, string $newLabel): void
    {
        $field = $this->resolveEnumField($entityName, $logicalName);
        $this->assertEnumFieldEditable($field, $logicalName);
        $this->assertValueBelongsToField($field['id'], $valueId);

        $newLabel = trim($newLabel);
        if ($newLabel === '') {
            throw new \InvalidArgumentException('La etiqueta no puede quedar vacía.');
        }

        $this->enumValues->updateValueLabel($valueId, $newLabel);
        $this->entities->invalidate();
    }

    /**
     * Guarda en un solo golpe TODAS las etiquetas editadas del catálogo
     * de un campo Lista, más (opcionalmente) un valor nuevo - la pantalla
     * "Valores" (B046) pasa a tener un único botón "Guardar" para
     * esto, en vez de un POST por fila (renameEnumValueLabel() vía un
     * controlador propio que existió hasta acá) - Cristian encontró en
     * vivo que la fila de "Agregar valor" tenía SU PROPIO botón "Guardar"
     * aparte, y hacía falta acordarse de cuál tocar. "Borrar" queda igual
     * que antes, sin pasar por acá (sigue siendo un botón + un controlador
     * propio, ahora vía formaction/name="_csrf_token" sobre este mismo
     * <form> - mismo patrón que las acciones masivas de B031/B033, nunca
     * un <form> anidado).
     *
     * Valida TODO antes de escribir nada - si cualquier etiqueta queda
     * vacía, o el valor nuevo es inválido/duplicado, no se escribe NADA,
     * ni siquiera las etiquetas que sí estaban bien - y solo escribe las
     * etiquetas que realmente cambiaron respecto a lo que ya había
     * (mismo criterio de "diff real" que
     * Http\EntityFormFields::onlyActualChanges()), para no pisar
     * modified_at de filas que el administrador ni tocó.
     *
     * @param array<string, string> $labelsByValueId value id => etiqueta
     *        tal como llega del formulario, para TODAS las filas ya
     *        cargadas (cambiadas o no)
     * @param string $newValue "Valor" del renglón "Agregar valor" - '' si
     *        no se está agregando nada en este submit
     * @param string $newLabel "Etiqueta" del mismo renglón - '' si no se
     *        está agregando nada
     * @param array<string, string> $colorsByValueId value id => color
     *        '#RRGGBB' ('' = sin color); un id ausente conserva su color
     * @param string|null $newColor color del valor nuevo
     */
    public function saveEnumValues(
        string $entityName,
        string $logicalName,
        array $labelsByValueId,
        string $newValue,
        string $newLabel,
        array $colorsByValueId = [],
        ?string $newColor = null,
    ): void {
        $field = $this->resolveEnumField($entityName, $logicalName);
        $this->assertEnumFieldEditable($field, $logicalName);

        $existing = $this->enumValues->valuesForField($field['id']);
        $existingById = [];
        foreach ($existing as $row) {
            $existingById[$row['id']] = $row;
        }

        $changes = [];
        foreach ($labelsByValueId as $valueId => $label) {
            if (!isset($existingById[$valueId])) {
                throw new \LogicException('El valor indicado no existe (o no pertenece a este campo).');
            }

            $label = trim((string) $label);
            if ($label === '') {
                throw new \InvalidArgumentException('La etiqueta no puede quedar vacía.');
            }

            if ($existingById[$valueId]['label'] !== $label) {
                $changes[$valueId] = $label;
            }
        }

        $colorChanges = [];
        foreach ($colorsByValueId as $valueId => $color) {
            if (!isset($existingById[$valueId])) {
                throw new \LogicException('El valor indicado no existe (o no pertenece a este campo).');
            }

            $color = EnumColor::normalize((string) $color);
            if (($existingById[$valueId]['color'] ?? null) !== $color) {
                $colorChanges[$valueId] = $color;
            }
        }

        $newColor = EnumColor::normalize($newColor);

        $newValue = trim($newValue);
        $newLabel = trim($newLabel);
        $addsValue = $newValue !== '' || $newLabel !== '';

        if ($addsValue) {
            if ($newValue === '' || $newLabel === '') {
                throw new \InvalidArgumentException('El valor y la etiqueta son obligatorios.');
            }

            foreach ($existing as $row) {
                if ($row['value'] === $newValue) {
                    throw new \LogicException(sprintf('El valor "%s" ya existe en este campo.', $newValue));
                }
            }
        }

        // Recién acá, con todo validado, se escribe - nada queda a mitad
        // de camino si algo de arriba hubiera fallado.
        foreach ($changes as $valueId => $label) {
            $this->enumValues->updateValueLabel($valueId, $label);
        }

        foreach ($colorChanges as $valueId => $color) {
            $this->enumValues->updateValueColor($valueId, $color);
        }

        if ($addsValue) {
            // Reusa addEnumValue() para el INSERT real (mismo id/sort_order
            // que ya calcula ahí, e invalida el catálogo por su cuenta) -
            // la validación de arriba está repetida a propósito, para que
            // el error salga ANTES de tocar las etiquetas editadas, nunca
            // después.
            $this->addEnumValue($entityName, $logicalName, $newValue, $newLabel, $newColor);
        } else {
            $this->entities->invalidate();
        }
    }

    /**
     * Borrado lógico (regla 9) de un valor del catálogo - una fila que ya
     * lo tenga guardado lo conserva tal cual, crudo, sin resolver a
     * ninguna etiqueta (mismo criterio que un campo deprecated,
     * FieldDefinition::$enumOptions ya no lo incluye).
     */
    public function deleteEnumValue(string $entityName, string $logicalName, string $valueId): void
    {
        $field = $this->resolveEnumField($entityName, $logicalName);
        $this->assertEnumFieldEditable($field, $logicalName);
        $this->assertValueBelongsToField($field['id'], $valueId);

        foreach ($this->enumValues->valuesForField($field['id']) as $existing) {
            if ($existing['id'] === $valueId) {
                $this->assertEnumValueNotUsedByDependency($entityName, $logicalName, (string) $existing['value']);
            }
        }

        $this->enumValues->deleteValue($valueId);
        $this->entities->invalidate();
    }

    /**
     * Fija (o borra, con null) la entidad de la que un campo Lista saca
     * sus opciones EN VIVO (B034) - alternativa al catálogo estático
     * manual de arriba (addEnumValue()/renameEnumValueLabel()/
     * deleteEnumValue()), nunca las dos cosas a la vez para el mismo campo
     * (ver el comentario de Schema\DbEntityMetaProvider::businessFields()
     * y de la columna en database/schema.sql). No borra ni toca ningún
     * valor cargado en el catálogo manual - apagar la fuente (pasando
     * null de nuevo) hace que ese catálogo, si tenía algo, vuelva a
     * usarse tal cual estaba.
     *
     * A propósito no exige "readable"/"editable" del actor sobre
     * $sourceEntity acá: esta es una decisión de esquema, tomada por un
     * administrador (ROLE_ADMIN en el controlador), no una lectura en
     * nombre de un actor de negocio en particular - la resolución
     * fila-por-fila SÍ se hace por actor real más adelante (Http\
     * EntityCreatePageController/EntityEditPageController, mismo criterio
     * que ya usan assignableUsers()/relationLabels() para el catálogo de
     * assignedUserId y los BelongsTo).
     */
    public function setFieldEnumSource(string $entityName, string $logicalName, ?string $sourceEntity): void
    {
        $field = $this->resolveEnumField($entityName, $logicalName);
        $this->assertEnumFieldEditable($field, $logicalName);

        if ($sourceEntity !== null && !$this->entities->has($sourceEntity)) {
            throw new \LogicException(sprintf('No existe ninguna entidad llamada "%s".', $sourceEntity));
        }

        $this->schema->updateFieldEnumSourceEntity($field['id'], $sourceEntity);

        // Mismo bug fix que setEntityFormula()/addEnumValue(): FieldDefinition::
        // $enumSourceEntity viaja dentro de EntityMeta - sin invalidar, un
        // get() posterior en el mismo request/test seguiría viendo la
        // foto vieja.
        $this->entities->invalidate();
    }

    /**
     * @return array{id: string, logicalName: string, columnName: string, type: string, nullable: bool, isPersonalData: bool, deprecated: bool, defaultValue: ?string, required: bool, requiredDefault: ?string}
     */
    private function resolveEnumField(string $entityName, string $logicalName): array
    {
        $field = $this->findFieldForEdit($entityName, $logicalName);

        if ($field['type'] !== FieldType::Enum->value) {
            throw new \LogicException(sprintf('"%s" no es un campo de tipo "Lista".', $logicalName));
        }

        return $field;
    }

    /** @param array{deprecated: bool, ...} $field */
    private function assertEnumFieldEditable(array $field, string $logicalName): void
    {
        if ($field['deprecated']) {
            throw new \LogicException(sprintf(
                'El campo "%s" está deprecado - no se puede modificar su catálogo de valores.',
                $logicalName,
            ));
        }
    }

    private function assertValueBelongsToField(string $fieldDefinitionId, string $valueId): void
    {
        foreach ($this->enumValues->valuesForField($fieldDefinitionId) as $existing) {
            if ($existing['id'] === $valueId) {
                return;
            }
        }

        throw new \LogicException('El valor indicado no existe (o no pertenece a este campo).');
    }

    /**
     * Logical names of the fields this entity has via field_definition -
     * the ones editField()/deleteField() can act on, as opposed to a
     * field hardcoded in a *Definition class
     * or a system column (id, timestamps), neither of which ever has a
     * field_definition row. Empty for an entity with no row in
     * entity_definition at all (never customized). The UI uses this to
     * decide, per field, whether to show "Editar"/"Borrar" at all.
     *
     * @return array<int, string>
     */
    public function managedFieldNames(string $entityName): array
    {
        $entity = $this->schema->findEntityDefinitionByName($entityName);

        return $entity === null ? [] : $this->schema->fieldLogicalNames($entity['id']);
    }

    /**
     * Soft-deletes the relation named $relationName, as seen from
     * $entity's own side (regla 9) - $entity puede ser cualquiera de los
     * dos lados (el que tiene la columna FK, o el que la recibe), $relationName
     * es el nombre de la relación TAL COMO aparece en el meta de $entity
     * (RelationDefinition::$name), nunca el de la entidad de enfrente.
     *
     * B005: antes esto se pedía por PAR de entidades ($entityA, $entityB),
     * suficiente mientras el esquema garantizaba una sola relación por
     * par - una vez que eso deja de ser cierto (self-relations,
     * relaciones múltiples entre el mismo par), el par ya no identifica
     * una relación única: hace falta el nombre. RelationGatewayInterface::
     * findByName() hace exactamente esa búsqueda (por entidad + nombre de
     * relación, sin importar de qué lado del par está $entity).
     *
     * Deliberadamente NO borra ni deprecia el campo FK que createRelation()
     * provisionó (decisión de Cristian): después de esto, ese
     * campo sigue existiendo como un campo `Id` normal en el lado
     * "muchos", visible y editable como cualquier otro.
     */
    public function deleteRelation(string $entity, string $relationName): void
    {
        $relation = $this->relations->findByName($entity, $relationName)
            ?? throw new \LogicException(sprintf(
                'No existe una relación llamada "%s" en "%s".',
                $relationName,
                $entity,
            ));

        $this->relations->delete($relation['id']);

        // Una dependencia que bloqueaba esta relación queda sin destino.
        $this->dropDependenciesOf($relation['manyEntity'], $relation['belongsToName']);
        $this->dropDependenciesOf($relation['oneEntity'], $relation['hasManyName']);

        $this->entities->invalidate();
    }

    /**
     * Sets, replaces or clears an entity's computed-field script. Un
     * solo script, evaluado TANTO al crear como al guardar (B032) - hasta
     * entonces esto guardaba dos scripts independientes, uno por evento
     * (formulaOnCreate/formulaOnUpdate); Cristian pidio en vivo sacar la
     * opcion "al crear" y correr siempre el mismo, sin duplicarlo en dos
     * cajas. Unlike field-level schema changes, this works for ANY entity
     * EntityMetaProviderInterface recognizes - code-defined or DB-defined,
     * managed/customizable or not (xplaya_entity_formula is deliberately
     * independent of xplaya_entity_definition) - because a computed-field
     * script only ever touches fields that already exist, it never adds
     * one.
     *
     * A non-null script is validated in full (FormulaEvaluatorInterface::
     * validate() - every "campo: expresión" line) BEFORE anything is
     * persisted, so a typo or a bad field reference is caught the moment
     * an administrator saves, not the first time a record triggers it.
     */
    public function setEntityFormula(string $entityName, ?string $formula): void
    {
        if (!$this->entities->has($entityName)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));
        }

        $meta = $this->entities->get($entityName);

        if ($formula !== null) {
            $this->formulas->validate($formula, $meta);
        }

        $this->entityFormulas->setFormula($entityName, $formula);

        // Bug fix: $formula viaja dentro de EntityMeta
        // (CompositeEntityMetaProvider::withFormulas()) - sin invalidar,
        // un get() posterior en el mismo request/test seguia sin ver la
        // formula recien guardada.
        $this->entities->invalidate();
    }

    /**
     * Guarda el árbol de filas/celdas del layout de detalle/formulario de
     * $entityName - un layout único, compartido entre la vista de detalle
     * y el formulario de alta/edición (nunca dos independientes). Igual
     * que setEntityFormula(), funciona para cualquier entidad que
     * EntityMetaProviderInterface reconozca, de código o de base, porque
     * xplaya_entity_layout es independiente de xplaya_entity_definition.
     *
     * $rows === [] no es un error - es la forma de volver al layout por
     * defecto: borra la fila guardada (LayoutGatewayInterface::save() con
     * un array vacío) y la próxima lectura recae en el fallback trivial de
     * DetailLayout::fallbackFrom(), que EntityMeta arma solo.
     *
     * Valida la forma completa ANTES de persistir nada - un ancho fuera de
     * 1-12, una fila que suma más de 12, un nombre de campo que no existe
     * en esta entidad, o un campo repetido dos veces, se rechazan enteros
     * en vez de guardar un árbol a medias que después rompería el render.
     *
     * @param array<int, array{cells: array<int, array{type: string, name?: string, width: int}>}> $rows
     */
    public function setDetailLayout(string $entityName, array $rows): void
    {
        if (!$this->entities->has($entityName)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));
        }

        $meta = $this->entities->get($entityName);
        $this->assertValidDetailLayout($rows, $meta);

        $this->layouts->save($entityName, $rows);

        // Mismo bug fix que setEntityFormula(): $detailLayout viaja
        // dentro de EntityMeta (CompositeEntityMetaProvider::withDetailLayout()) -
        // sin invalidar, un get() posterior en el mismo request/test
        // seguiría viendo el árbol viejo.
        $this->entities->invalidate();
    }

    /**
     * Reemplaza TODAS las dependencias de $entityName de una vez (un solo
     * "Guardar", como el layout): cada regla dice que el campo afectado solo
     * se muestra, o solo es obligatorio, cuando el campo de referencia cumple
     * la condición. Valida todo antes de escribir nada.
     *
     * Lo que se compara sale siempre del conjunto posible del campo de
     * referencia: una lista con catálogo solo admite valores de ese catálogo,
     * un Sí/No solo Sí o No, y cualquier otro tipo solo "vacío / con valor".
     * (Que un registro de la entidad fuente de una lista exista lo comprueba
     * quien llama - aquí no hay lectura de registros.)
     *
     * @param array<int, array{targetField: string, effect: string, controllerField: string, operator: string, values?: array<int, string>}> $rules
     */
    public function setFieldDependencies(string $entityName, array $rules): void
    {
        if ($this->dependencies === null) {
            throw new \LogicException('Las dependencias entre campos no están disponibles en esta instalación.');
        }

        if (!$this->entities->has($entityName)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));
        }

        $meta = $this->entities->get($entityName);
        $normalized = [];
        foreach ($rules as $rule) {
            $normalized[] = $this->normalizeDependencyRule($meta, $rule);
        }

        $this->assertNoDependencyCycle($normalized);

        $this->dependencies->replaceForEntity($entityName, $normalized);
        $this->entities->invalidate();
    }

    /**
     * @param array<string, mixed> $rule
     * @return array{targetField: string, effect: string, controllerField: string, operator: string, values: array<int, string>}
     */
    private function normalizeDependencyRule(EntityMeta $meta, array $rule): array
    {
        $targetName = (string) ($rule['targetField'] ?? '');
        $controllerName = (string) ($rule['controllerField'] ?? '');

        $target = $meta->fieldByLogicalName($targetName);
        // El destino también puede ser una relación declarada por un
        // administrador (registros relacionados del padre). Si el nombre
        // existe como campo y como relación, manda el campo.
        $targetRelation = $target === null ? $this->lockableRelation($meta, $targetName) : null;
        if ($target === null && $targetRelation === null) {
            throw new \LogicException(sprintf('Campo desconocido en "%s": "%s".', $meta->name, $targetName));
        }

        $byRecordState = $controllerName === FieldDependency::RECORD_STATE;
        $controller = $byRecordState
            ? null
            : ($meta->fieldByLogicalName($controllerName)
                ?? throw new \LogicException(sprintf('Campo desconocido en "%s": "%s".', $meta->name, $controllerName)));

        foreach ([$target, $controller] as $field) {
            if ($field !== null && $field->visibility !== FieldVisibility::Standard) {
                throw new \LogicException(sprintf('El campo "%s" no admite dependencias (es de sistema, interno o está deprecado).', $field->logicalName));
            }
        }

        // Un campo de solo lectura (fijo o calculado por la fórmula) nadie lo
        // rellena a mano ni se vuelve a dejar de solo lectura: solo se puede
        // mostrar u ocultar según otro campo.
        if ($target !== null && $target->readOnly && !in_array($rule['effect'] ?? '', [DependencyEffect::Visible->value, DependencyEffect::Hidden->value], true)) {
            throw new \LogicException(sprintf('El campo "%s" es de solo lectura (fijo o calculado por la fórmula): solo se puede mostrar u ocultar según otro campo.', $targetName));
        }

        if ($targetRelation !== null && ($rule['effect'] ?? '') !== DependencyEffect::ReadOnly->value) {
            throw new \LogicException(sprintf('Los registros relacionados "%s" solo se pueden dejar de solo lectura: no se pueden ocultar ni exigir.', $targetName));
        }

        if ($targetName === $controllerName) {
            throw new \LogicException(sprintf('El campo "%s" no puede depender de sí mismo.', $targetName));
        }

        $effect = DependencyEffect::tryFrom((string) ($rule['effect'] ?? ''))
            ?? throw new \LogicException(sprintf('Efecto desconocido para "%s": "%s".', $targetName, (string) ($rule['effect'] ?? '')));
        $operator = DependencyOperator::tryFrom((string) ($rule['operator'] ?? ''))
            ?? throw new \LogicException(sprintf('Operador desconocido para "%s": "%s".', $targetName, (string) ($rule['operator'] ?? '')));

        $values = [];
        foreach ((array) ($rule['values'] ?? []) as $value) {
            if (!is_string($value) && !is_int($value)) {
                throw new \LogicException('Cada valor de una dependencia debe ser un texto.');
            }
            $values[] = (string) $value;
        }
        $values = array_values(array_unique($values));

        if ($controller === null) {
            if ($operator !== DependencyOperator::Equals || count($values) !== 1 || !in_array($values[0], [FieldDependency::STATE_NEW, FieldDependency::STATE_SAVED], true)) {
                throw new \LogicException('La condición sobre el estado del registro debe ser "es" recién creado o "es" ya guardado.');
            }
        } else {
            $this->assertConditionFitsField($controller, $operator, $values);
        }

        return [
            'targetField' => $targetName,
            'effect' => $effect->value,
            'controllerField' => $controllerName,
            'operator' => $operator->value,
            'values' => $values,
        ];
    }

    /**
     * La relación de $meta que una dependencia puede dejar de solo lectura:
     * solo las que declaró un administrador (las hardcodeadas, como los
     * equipos y roles de un usuario, ya tienen su propia pantalla) y que se
     * muestran como panel o campo del padre (HasMany sin tabla puente,
     * Muchos a Muchos con tabla puente propia, Uno a Uno por el lado recíproco).
     */
    private function lockableRelation(EntityMeta $meta, string $name): ?RelationDefinition
    {
        $relation = $meta->relation($name);
        if ($relation === null || !$relation->isManaged) {
            return null;
        }

        $lockable = match ($relation->type) {
            RelationType::HasMany => $relation->viaTable === null,
            RelationType::ManyToMany => $relation->viaTable !== null,
            RelationType::HasOne => true,
            default => false,
        };

        return $lockable ? $relation : null;
    }

    /** @param array<int, string> $values */
    private function assertConditionFitsField(FieldDefinition $controller, DependencyOperator $operator, array $values): void
    {
        $name = $controller->logicalName;

        if ($controller->type === FieldType::Bool) {
            $allowed = [DependencyOperator::Equals];
        } elseif ($controller->type === FieldType::Enum && ($controller->enumOptions !== [] || $controller->enumSourceEntity !== null)) {
            $allowed = [DependencyOperator::In, DependencyOperator::NotIn, DependencyOperator::Empty, DependencyOperator::NotEmpty];
            if ($controller->enumOptions !== []) {
                $allowed[] = DependencyOperator::Equals;
            }
        } else {
            $allowed = [DependencyOperator::Empty, DependencyOperator::NotEmpty];
        }

        if (!in_array($operator, $allowed, true)) {
            throw new \LogicException(sprintf('El operador "%s" no se puede usar con el campo "%s".', $operator->value, $name));
        }

        if (!$operator->needsValues()) {
            if ($values !== []) {
                throw new \LogicException(sprintf('La condición sobre "%s" no lleva valores.', $name));
            }

            return;
        }

        if ($values === []) {
            throw new \LogicException(sprintf('La condición sobre "%s" necesita al menos un valor.', $name));
        }

        if ($operator === DependencyOperator::Equals && count($values) !== 1) {
            throw new \LogicException(sprintf('La condición "es" sobre "%s" lleva exactamente un valor.', $name));
        }

        if ($controller->type === FieldType::Bool) {
            if (array_diff($values, ['0', '1']) !== []) {
                throw new \LogicException(sprintf('"%s" solo se puede comparar con Sí o No.', $name));
            }

            return;
        }

        if ($controller->enumOptions !== []) {
            $valid = array_map(static fn ($option): string => $option->value, $controller->enumOptions);
            $unknown = array_diff($values, $valid);
            if ($unknown !== []) {
                throw new \LogicException(sprintf('El valor "%s" no está entre los valores de "%s".', (string) reset($unknown), $name));
            }
        }
    }

    /** @param array<int, array{targetField: string, controllerField: string}> $rules */
    private function assertNoDependencyCycle(array $rules): void
    {
        $edges = [];
        foreach ($rules as $rule) {
            $edges[$rule['targetField']][$rule['controllerField']] = true;
        }

        $state = [];
        $visit = function (string $field) use (&$visit, &$state, $edges): void {
            if (($state[$field] ?? 0) === 2) {
                return;
            }
            if (($state[$field] ?? 0) === 1) {
                throw new \LogicException(sprintf('Las dependencias forman un ciclo que pasa por "%s".', $field));
            }
            $state[$field] = 1;
            foreach (array_keys($edges[$field] ?? []) as $next) {
                $visit($next);
            }
            $state[$field] = 2;
        };

        foreach (array_keys($edges) as $field) {
            $visit($field);
        }
    }

    /** Quita las dependencias que nombran a $logicalName (como afectado o como referencia). */
    private function dropDependenciesOf(string $entityName, string $logicalName): void
    {
        if ($this->dependencies === null) {
            return;
        }

        $current = $this->dependencies->findAll()[$entityName] ?? [];
        $kept = array_values(array_filter(
            $current,
            static fn (array $rule): bool => $rule['targetField'] !== $logicalName && $rule['controllerField'] !== $logicalName,
        ));

        if (count($kept) !== count($current)) {
            $this->dependencies->replaceForEntity($entityName, $kept);
        }
    }

    /** Impide borrar un valor de catálogo que alguna dependencia usa. */
    private function assertEnumValueNotUsedByDependency(string $entityName, string $logicalName, string $value): void
    {
        if ($this->dependencies === null) {
            return;
        }

        $targets = [];
        foreach ($this->dependencies->findAll()[$entityName] ?? [] as $rule) {
            if ($rule['controllerField'] === $logicalName && in_array($value, $rule['values'], true)) {
                $targets[$rule['targetField']] = true;
            }
        }

        if ($targets !== []) {
            throw new \LogicException(sprintf(
                'No se puede borrar el valor "%s": lo usan reglas de dependencia (campos afectados: %s). Quita primero esas reglas.',
                $value,
                implode(', ', array_keys($targets)),
            ));
        }
    }

    /**
     * @param array<int, mixed> $rows
     */
    private function assertValidDetailLayout(array $rows, EntityMeta $meta): void
    {
        $knownFieldNames = array_map(
            static fn (FieldDefinition $f): string => $f->logicalName,
            $meta->fields,
        );
        $seenFieldNames = [];
        $seenReportIds = [];

        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['cells']) || !is_array($row['cells']) || $row['cells'] === []) {
                throw new \LogicException('Cada fila del layout necesita al menos una celda.');
            }

            $widthSum = 0;

            foreach ($row['cells'] as $cell) {
                if (!is_array($cell) || !isset($cell['type'], $cell['width'])) {
                    throw new \LogicException('Cada celda del layout necesita "type" y "width".');
                }

                $width = $cell['width'];
                if (!is_int($width) || $width < 1 || $width > 12) {
                    throw new \LogicException('El ancho de una celda debe ser un entero entre 1 y 12.');
                }
                $widthSum += $width;

                // El espaciador no tiene contenido ni nombre - existe solo
                // para que una celda después de él pueda empezar más allá
                // de la columna 0 (por ejemplo, un campo alineado a la
                // derecha de la fila) sin perder esa posición al guardar.
                if ($cell['type'] === 'separator' || $cell['type'] === 'spacer') {
                    continue;
                }

                // Una celda de informe nombra un informe, no un campo: aca solo
                // se exige un id; si el informe ya no existe o no apunta a
                // esta entidad, la pantalla de detalle simplemente no lo pinta.
                if ($cell['type'] === 'report') {
                    $reportId = $cell['name'] ?? null;
                    if (!is_string($reportId) || $reportId === '') {
                        throw new \LogicException('Una celda de informe necesita el id del informe.');
                    }
                    if (isset($seenReportIds[$reportId])) {
                        throw new \LogicException('Un informe aparece más de una vez en el layout.');
                    }
                    $seenReportIds[$reportId] = true;
                    continue;
                }

                if ($cell['type'] !== 'field') {
                    throw new \LogicException(sprintf('Tipo de celda desconocido en el layout: "%s".', (string) $cell['type']));
                }

                $name = $cell['name'] ?? null;
                if (is_string($name) && RelatedPath::isPath($name)) {
                    // Campo de un registro relacionado: solo se muestra.
                    RelatedPath::trace($name, $meta, $this->entities);
                } elseif (!is_string($name) || $name === '' || !in_array($name, $knownFieldNames, true)) {
                    throw new \LogicException(sprintf('Campo desconocido en el layout de "%s": "%s".', $meta->name, (string) $name));
                }

                if (isset($seenFieldNames[$name])) {
                    throw new \LogicException(sprintf('El campo "%s" aparece más de una vez en el layout.', $name));
                }
                $seenFieldNames[$name] = true;
            }

            if ($widthSum > 12) {
                throw new \LogicException('El ancho total de una fila del layout no puede superar 12.');
            }
        }
    }

    /**
     * Guarda que campos muestra la VISTA LISTA de $entityName y en que
     * orden (B040) - independiente de setDetailLayout() de arriba (ese es
     * el layout de detalle/formulario) y de xplaya_entity_definition,
     * porque xplaya_entity_list_layout es una tabla propia: alcanza por
     * igual a cualquier entidad que EntityMetaProviderInterface reconozca,
     * de codigo o de base.
     *
     * $columns === [] no es un error - es la forma de volver al conjunto
     * por defecto: borra la fila guardada (ListLayoutGatewayInterface::save()
     * con un array vacio) y la proxima lectura recae en el $listFields que
     * la propia entidad ya traia (el curado a mano de su *Definition de
     * codigo, o el conjunto fijo de Schema\DbEntityMetaProvider para una
     * entidad del Entity Manager).
     *
     * Valida la lista completa ANTES de persistir nada - un nombre de
     * campo que no existe en esta entidad, o repetido dos veces, se
     * rechaza entera en vez de guardar una lista a medias. Igual que
     * assertValidDetailLayout(), no restringe por FieldVisibility: un
     * nombre de campo que exista en la entidad alcanza, porque el layout
     * nunca otorga acceso (Access\Meta\Layout, docblock de la clase) - un
     * actor sin permiso de lectura sobre ese campo simplemente no lo ve
     * renderizado en la lista, FieldSecurity decide eso en tiempo de
     * request, no esta validacion.
     *
     * $widths (pedido de Cristian, con capturas: la cabecera y los datos
     * del picker de registros relacionados no quedaban alineados en
     * columnas iguales - "que se vea ordenado, es decir, como grilla" -
     * ni siquiera ya siendo CSS grid; EspoCRM resuelve esto con un ancho
     * explícito en % o px por columna) es OPCIONAL y por nombre de campo -
     * un campo de $columns ausente de este mapa reparte el espacio
     * sobrante proporcionalmente, mismo comportamiento que regía antes de
     * este pedido. Se valida (formato, y que solo nombre campos presentes
     * en $columns) y se combina con $columns ANTES de persistir, en un
     * solo array de `{field, width}` (ver el docblock de
     * ListLayoutGatewayInterface sobre por qué esta forma, y por qué una
     * fila vieja de puro strings sigue funcionando sin migración).
     *
     * @param array<int, string> $columns
     * @param array<string, ?string> $widths
     * @param array<int, string> $hiddenCurrency Columnas de monto cuyo selector de moneda no se muestra
     * @param array<string, bool>|null $links Columna => lleva enlace; null deja el comportamiento por defecto
     */
    public function setListColumns(string $entityName, array $columns, array $widths = [], array $hiddenCurrency = [], ?array $links = null, ?array $sort = null): void
    {
        if (!$this->entities->has($entityName)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));
        }

        $meta = $this->entities->get($entityName);
        $this->assertValidListColumns($columns, $meta);
        $this->assertValidColumnWidths($widths, $columns);

        $saved = $this->columnsWithWidths($columns, $widths);
        foreach ($saved as $i => $entry) {
            if (in_array($entry['field'], $hiddenCurrency, true)) {
                $saved[$i]['noCurrency'] = true;
            }
            if ($links !== null) {
                $saved[$i]['link'] = (bool) ($links[$entry['field']] ?? false);
            }
        }
        $saved = $this->columnsWithSort($saved, $sort ?? array_intersect_key($meta->layout->listSort, array_flip($columns)), $meta);
        $this->listLayouts->save($entityName, $saved);

        // Mismo bug fix que setDetailLayout(): $listFields viaja dentro de
        // EntityMeta (CompositeEntityMetaProvider::withListColumns()) - sin
        // invalidar, un get() posterior en el mismo request/test seguiria
        // viendo la lista vieja.
        $this->entities->invalidate();
    }

    /**
     * Define qué campos recorre el cuadro de búsqueda del listado de una
     * entidad. Una lista vacía vuelve al conjunto por defecto. Valida que
     * cada nombre sea un campo conocido, buscable (ni interno ni
     * deprecado) y sin repetir, antes de guardar nada.
     *
     * @param array<int, string> $fields
     */
    public function setSearchFields(string $entityName, array $fields): void
    {
        if ($this->searchLayouts === null) {
            throw new \LogicException('La búsqueda configurable no está disponible en esta instancia.');
        }
        if (!$this->entities->has($entityName)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));
        }

        $meta = $this->entities->get($entityName);
        $searchable = [];
        foreach ($meta->fields as $field) {
            if ($field->visibility !== FieldVisibility::Internal && $field->visibility !== FieldVisibility::Deprecated) {
                $searchable[$field->logicalName] = true;
            }
        }

        $seen = [];
        foreach ($fields as $name) {
            if (!is_string($name) || !isset($searchable[$name])) {
                throw new \LogicException(sprintf('Campo no buscable en "%s": "%s".', $meta->name, is_string($name) ? $name : gettype($name)));
            }
            if (isset($seen[$name])) {
                throw new \LogicException(sprintf('Campo repetido en la búsqueda de "%s": "%s".', $meta->name, $name));
            }
            $seen[$name] = true;
        }

        $this->searchLayouts->save($entityName, array_values($fields));
        $this->entities->invalidate();
    }

    /**
     * Una columna que es una ruta a un campo de un registro relacionado
     * (solo se muestra): tiene que poder recorrerse contra el catálogo y no
     * puede ser la primera, que es la que identifica al registro en todas
     * las pantallas que lo nombran.
     */
    private function assertValidRelatedPathColumn(string $path, int|string $position, EntityMeta $meta): void
    {
        if ($position === 0) {
            throw new \LogicException(sprintf('La primera columna debe ser un campo propio de "%s", no un campo de un registro relacionado ("%s").', $meta->name, $path));
        }

        RelatedPath::trace($path, $meta, $this->entities);
    }

    /**
     * @param array<int, mixed> $columns
     */
    private function assertValidListColumns(array $columns, EntityMeta $meta): void
    {
        $knownFieldNames = array_map(
            static fn (FieldDefinition $f): string => $f->logicalName,
            $meta->fields,
        );
        $seenFieldNames = [];

        foreach ($columns as $position => $name) {
            if (is_string($name) && RelatedPath::isPath($name)) {
                $this->assertValidRelatedPathColumn($name, $position, $meta);
            } elseif (!is_string($name) || $name === '' || !in_array($name, $knownFieldNames, true)) {
                throw new \LogicException(sprintf('Campo desconocido en la vista lista de "%s": "%s".', $meta->name, is_string($name) ? $name : gettype($name)));
            }

            if (isset($seenFieldNames[$name])) {
                throw new \LogicException(sprintf('El campo "%s" aparece más de una vez en la vista lista.', $name));
            }
            $seenFieldNames[$name] = true;
        }
    }

    /**
     * Un ancho vacío/null es "sin ancho explícito" (reparto proporcional),
     * nunca un error - solo se valida el FORMATO de un ancho realmente
     * dado ("120px"/"20%"/"20.5%", entero o decimal seguido de px o %), y
     * que solo nombre campos que efectivamente están en $columns - un
     * ancho para un campo que no se muestra sería dato huérfano, mismo
     * espíritu que assertValidListColumns() no permitiendo un campo
     * desconocido.
     *
     * @param array<int, mixed> $widths
     * @param array<int, string> $columns
     */
    private function assertValidColumnWidths(array $widths, array $columns): void
    {
        foreach ($widths as $name => $width) {
            if (!is_string($name) || !in_array($name, $columns, true)) {
                throw new \LogicException(sprintf('Ancho para un campo que no está en la lista: "%s".', is_string($name) ? $name : (string) $name));
            }

            if ($width === null || $width === '') {
                continue;
            }

            if (!is_string($width) || preg_match('/^\d+(?:\.\d+)?(?:px|%)$/', $width) !== 1) {
                throw new \LogicException(sprintf('Ancho inválido para el campo "%s": "%s" (usa algo como "120px" o "20%%").', $name, is_string($width) ? $width : gettype($width)));
            }
        }
    }

    /**
     * Agrega a cada columna guardada su lugar en el orden fijado. Solo se
     * ordena por campos propios que se muestran en la lista, con un valor
     * comparable, y por tres como máximo.
     *
     * @param array<int, array<string, mixed>> $saved
     * @param array<mixed> $sort Campo => 'asc'|'desc', en orden de prioridad
     * @return array<int, array<string, mixed>>
     */
    private function columnsWithSort(array $saved, array $sort, EntityMeta $meta): array
    {
        if (count($sort) > Layout::MAX_SORT_FIELDS) {
            throw new \LogicException(sprintf('Se puede ordenar por %d columnas como máximo.', Layout::MAX_SORT_FIELDS));
        }

        $sortable = [];
        foreach ($meta->fields as $field) {
            if (!in_array($field->type, [FieldType::Matrix, FieldType::File, FieldType::Files], true)) {
                $sortable[$field->logicalName] = true;
            }
        }

        $positions = [];
        foreach (array_keys($sort) as $position => $name) {
            if (!isset($sortable[$name]) || !in_array($name, array_column($saved, 'field'), true)) {
                throw new \LogicException(sprintf('No se puede ordenar por "%s".', $name));
            }
            if (!in_array($sort[$name], ['asc', 'desc'], true)) {
                throw new \LogicException(sprintf('Sentido de orden inválido para "%s".', $name));
            }
            $positions[$name] = $position + 1;
        }

        foreach ($saved as $i => $entry) {
            if (isset($positions[$entry['field']])) {
                $saved[$i]['sort'] = $sort[$entry['field']];
                $saved[$i]['sortPosition'] = $positions[$entry['field']];
            }
        }

        return $saved;
    }

    /**
     * @param array<int, string> $columns
     * @param array<string, ?string> $widths
     * @return array<int, array{field: string, width: ?string}>
     */
    private function columnsWithWidths(array $columns, array $widths): array
    {
        return array_map(
            static function (string $name) use ($widths): array {
                $width = $widths[$name] ?? null;

                return ['field' => $name, 'width' => ($width === null || $width === '') ? null : $width];
            },
            $columns,
        );
    }

    /**
     * Guarda que campos muestra la tabla COMPACTA de $entityName cuando
     * aparece como HIJO en la vista de un padre (B041, pedido de
     * Cristian: "layout/smallList... la que se muestra en la vista de la
     * entidad Padre") - independiente de setListColumns() de arriba (esa
     * es la vista lista propia de la entidad, /entities/{tipo}) y de
     * xplaya_entity_definition, porque xplaya_entity_small_list_layout es
     * una tabla propia: alcanza por igual a cualquier entidad que
     * EntityMetaProviderInterface reconozca, de código o de base.
     *
     * $columns === [] no es un error - es la forma de volver al conjunto
     * por defecto (Access\Meta\EntityMeta::DEFAULT_SMALL_FIELDS filtrado
     * contra los campos reales, o Access\Meta\Layout::$smallListFields si
     * la *Definition de código declaró el suyo propio).
     *
     * Reusa assertValidListColumns() de arriba sin cambios - la validación
     * (nombres de campo conocidos, sin repetidos, sin restricción por
     * FieldVisibility) es exactamente la misma que para la vista lista
     * propia, solo cambia la tabla donde termina guardado. $widths reusa,
     * de la misma forma, assertValidColumnWidths()/columnsWithWidths() -
     * ver el docblock de setListColumns() sobre el pedido que los motiva.
     *
     * $showCreateButton/$showAttachButton (B048, pedido de Cristian: "los
     * botones ... son opcionales segun contexto del proceso y relacion
     * padre-hijo. Agrega a layout/small-list la opcion de mostrar/ocultar
     * estos botones") son el default GLOBAL de esta entidad como hijo,
     * para CUALQUIER padre que la relacione - ver Access\Meta\Layout::
     * $smallListShowCreateButton. null equivale a mostrado (true); una
     * relacion padre-hijo especifica puede pisar este default desde
     * setRelationButtonLayout() de mas abajo. Sin validacion propia mas
     * alla del tipo: a diferencia de $columns, cualquier combinacion de
     * los dos flags es valida.
     *
     * @param array<int, string> $columns
     * @param array<string, ?string> $widths
     */
    public function setSmallListColumns(string $entityName, array $columns, array $widths = [], ?bool $showCreateButton = null, ?bool $showAttachButton = null, array $hiddenCurrency = [], ?array $links = null, ?array $sort = null): void
    {
        if (!$this->entities->has($entityName)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));
        }

        $meta = $this->entities->get($entityName);
        $this->assertValidListColumns($columns, $meta);
        $this->assertValidColumnWidths($widths, $columns);

        $saved = $this->columnsWithWidths($columns, $widths);
        foreach ($saved as $i => $entry) {
            if (in_array($entry['field'], $hiddenCurrency, true)) {
                $saved[$i]['noCurrency'] = true;
            }
            if ($links !== null) {
                $saved[$i]['link'] = (bool) ($links[$entry['field']] ?? false);
            }
        }
        $saved = $this->columnsWithSort($saved, $sort ?? array_intersect_key($meta->layout->smallListSort, array_flip($columns)), $meta);
        $this->smallListLayouts->save($entityName, $saved, $showCreateButton, $showAttachButton);

        // Mismo bug fix que setListColumns(): EntityMeta::$smallListFields
        // viaja dentro de EntityMeta (CompositeEntityMetaProvider::
        // withSmallListColumns()) - sin invalidar, un get() posterior en
        // el mismo request/test seguiría viendo la lista vieja.
        $this->entities->invalidate();
    }

    /**
     * Guarda, de un solo golpe, TODAS las excepciones puntuales de
     * mostrar/ocultar boton de $parentEntity - la pantalla "layout/
     * relations" (B048, "un apartado aparte de la entidad" que Cristian
     * pidio, inspirado en el Layout Manager de EspoCRM) tiene un unico
     * "Guardar" para todas sus relaciones a la vez, mismo criterio que
     * saveEnumValues() (B046).
     *
     * Valida TODO antes de escribir nada: cada nombre de relacion en
     * $settingsByRelationName tiene que ser una relacion ELEGIBLE de
     * $parentEntity (misma condicion que Http\Controller\
     * EntityDetailPageController::relatedSections() usa para decidir si
     * una relacion entra al panel: HasMany por clave foranea, o ManyToMany
     * administrada via Entity Manager - una relacion que nunca aparece en
     * ese panel no tiene ningun boton que mostrar u ocultar), y tiene que
     * cubrir TODAS las relaciones elegibles de $parentEntity, ni una de
     * mas ni una de menos - el formulario de esa pantalla siempre manda
     * su estado completo (mismo motivo que saveEnumValues() valida "todo o
     * nada": esta pantalla no tiene forma de guardar una relacion sola).
     *
     * Cada relación también puede traer 'visible' (si su panel se muestra en
     * el detalle, por defecto sí) y 'position' (orden de los paneles).
     *
     * @param array<string, array{showCreateButton: ?bool, showAttachButton: ?bool, visible?: bool, position?: ?int, gridEdit?: bool}> $settingsByRelationName
     */
    public function setRelationButtonLayout(string $parentEntity, array $settingsByRelationName): void
    {
        if (!$this->entities->has($parentEntity)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $parentEntity));
        }

        $meta = $this->entities->get($parentEntity);
        $eligibleNames = [];
        foreach ($meta->relations as $relation) {
            $isForeignKeyHasMany = $relation->type === RelationType::HasMany && $relation->viaTable === null;
            $isManagedManyToMany = $relation->type === RelationType::ManyToMany && $relation->viaTable !== null && $relation->isManaged;

            if ($isForeignKeyHasMany || $isManagedManyToMany || $relation->type === RelationType::HasOne) {
                $eligibleNames[$relation->name] = true;
            }
        }

        foreach ($settingsByRelationName as $relationName => $flags) {
            if (!isset($eligibleNames[$relationName])) {
                throw new \LogicException(sprintf('"%s" no es una relación con botones configurables en "%s".', $relationName, $parentEntity));
            }
        }

        // La grilla editable solo existe para los hijos por clave foránea:
        // una relación de tabla puente o de un solo registro no tiene filas
        // propias que editar.
        $gridCapable = [];
        foreach ($meta->relations as $relation) {
            if ($relation->type === RelationType::HasMany && $relation->viaTable === null) {
                $gridCapable[$relation->name] = true;
            }
        }
        foreach ($settingsByRelationName as $relationName => $flags) {
            if (($flags['gridEdit'] ?? false) && !isset($gridCapable[$relationName])) {
                throw new \LogicException(sprintf('"%s" no admite grilla editable: solo las relaciones de uno a muchos.', $relationName));
            }
        }

        foreach (array_keys($eligibleNames) as $relationName) {
            if (!isset($settingsByRelationName[$relationName])) {
                throw new \LogicException(sprintf('Falta la relación "%s" en los datos enviados.', $relationName));
            }
        }

        $this->relationButtonLayouts->saveAll($parentEntity, $settingsByRelationName);

        // RelationDefinition::$showCreateButton/$showAttachButton viajan
        // dentro de EntityMeta (Schema\CompositeEntityMetaProvider::
        // withRelationButtonOverrides()) - sin invalidar, un get()
        // posterior en el mismo request/test seguiría viendo los flags
        // viejos.
        $this->entities->invalidate();
    }

    /**
     * Guarda el árbol de filas/celdas del formulario COMPACTO que se usa
     * dentro del modal de crear/editar un hijo desde la vista de un padre
     * (B041, pedido de Cristian: "layout/smallDetail... la que se muestra
     * en la vista de la entidad Padre en el modal para crear o editar") -
     * independiente de setDetailLayout() de arriba (ese es el layout de
     * detalle/formulario COMPLETO) y de xplaya_entity_definition, porque
     * xplaya_entity_small_detail_layout es una tabla propia.
     *
     * $rows === [] no es un error - misma forma de volver al default que
     * setSmallListColumns() de arriba (ver el docblock de
     * SmallDetailLayoutGatewayInterface sobre por qué
     * CompositeEntityMetaProvider descarta un árbol vacío guardado acá, a
     * diferencia de setDetailLayout()).
     *
     * Reusa assertValidDetailLayout() de arriba sin cambios - misma forma
     * (filas de celdas, anchos 1-12, suma <= 12), solo cambia la tabla
     * donde termina guardado.
     *
     * @param array<int, array{cells: array<int, array{type: string, name?: string, width: int}>}> $rows
     */
    public function setSmallDetailLayout(string $entityName, array $rows): void
    {
        if (!$this->entities->has($entityName)) {
            throw new \LogicException(sprintf('No entity named "%s" exists.', $entityName));
        }

        $meta = $this->entities->get($entityName);
        $this->assertValidDetailLayout($rows, $meta);

        $this->smallDetailLayouts->save($entityName, $rows);

        // Mismo bug fix que setDetailLayout(): EntityMeta::$smallDetailLayout
        // viaja dentro de EntityMeta (CompositeEntityMetaProvider::
        // withSmallDetailLayout()) - sin invalidar, un get() posterior en
        // el mismo request/test seguiría viendo el árbol viejo.
        $this->entities->invalidate();
    }

    /**
     * Read-only lookup for the console (there is no UI): lets an
     * administrator check a job's progress before deciding to contract it,
     * or to see why it failed.
     */
    public function jobStatus(string $jobId): SchemaJob
    {
        return $this->schema->findSchemaJob($jobId)
            ?? throw new \LogicException(sprintf('No schema job "%s" exists.', $jobId));
    }

    /**
     * "Contract": the old field is retired - its column and data stay,
     * it simply stops being served (FieldVisibility::Deprecated).
     * Deliberately a second call, never triggered automatically when
     * the backfill finishes.
     */
    public function contractFieldTypeChange(string $jobId): void
    {
        $job = $this->schema->findSchemaJob($jobId)
            ?? throw new \LogicException(sprintf('No schema job "%s" exists.', $jobId));

        if ($job->status() !== SchemaJobStatus::Applied) {
            throw new \LogicException(sprintf(
                'Schema job "%s" is "%s", not "applied" - the backfill has to finish before the old '
                . 'field can be retired.',
                $jobId,
                $job->getStatus(),
            ));
        }

        $this->schema->markFieldDeprecated($job->oldFieldDefinitionId);

        // Bug fix: "deprecated" es parte de la visibilidad que
        // EntityMeta expone (deprecatedFields()/layout) - sin invalidar, un
        // get() posterior en el mismo request/test seguia mostrando el campo
        // viejo como si nada.
        $this->entities->invalidate();
    }

    private function verifySystemColumns(string $tableName, bool $supportsOwnScope): void
    {
        $columns = $this->schema->describeColumns($tableName);

        $expected = ['id', 'created_at', 'modified_at', 'created_by_id', 'modified_by_id', 'deleted'];
        if ($supportsOwnScope) {
            $expected[] = 'assigned_user_id';
        }

        foreach ($expected as $column) {
            if (!isset($columns[$column])) {
                throw new \RuntimeException(sprintf(
                    'CREATE TABLE for "%s" did not produce the expected column "%s", verified against '
                    . 'information_schema - the definition stays not-ready.',
                    $tableName,
                    $column,
                ));
            }
        }
    }

    private function verifyJunctionTable(string $tableName, string $columnA, string $columnB): void
    {
        $columns = $this->schema->describeColumns($tableName);

        foreach (['id', $columnA, $columnB, 'deleted'] as $column) {
            if (!isset($columns[$column])) {
                throw new \RuntimeException(sprintf(
                    'CREATE TABLE for junction table "%s" did not produce the expected column "%s", '
                    . 'verified against information_schema.',
                    $tableName,
                    $column,
                ));
            }
        }
    }

    private function verifyColumn(string $tableName, string $columnName, bool $expectedNullable): void
    {
        $columns = $this->schema->describeColumns($tableName);

        if (!isset($columns[$columnName])) {
            throw new \RuntimeException(sprintf(
                'ADD COLUMN "%s" on "%s" did not take effect, verified against information_schema '
                . '- the field stays not-ready.',
                $columnName,
                $tableName,
            ));
        }

        if ($columns[$columnName]['nullable'] !== $expectedNullable) {
            throw new \RuntimeException(sprintf(
                'Column "%s" on "%s" has nullable=%s, expected %s.',
                $columnName,
                $tableName,
                $columns[$columnName]['nullable'] ? 'true' : 'false',
                $expectedNullable ? 'true' : 'false',
            ));
        }
    }
}
