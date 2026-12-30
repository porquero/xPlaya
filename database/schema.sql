-- ============================================================
-- xPlaya - Base CRM engine (Phase 1 prototype)
-- Engine: MySQL 8.0+ / MariaDB 10.6+
-- Charset: utf8mb4 / utf8mb4_unicode_ci - Engine: InnoDB
--
-- NO FOREIGN KEYS ANYWHERE, on purpose. This mirrors EspoCRM's own
-- approach (confirmed against a real production dump of Cristian's
-- EspoCRM `account` table plus EspoCRM's public source and docs).
-- Referential integrity is enforced exclusively by the data access layer
-- (backend/core/Access), never by the database. This is what lets the
-- future Entity Manager add/drop entities and fields without ever
-- hitting a constraint violation - the trade-off this
-- accepts (integrity depends entirely on nothing writing outside the
-- access layer, ever).
--
-- IDs: entity tables use an application-generated VARCHAR(24) id
-- (matching EspoCRM's own id shape), never AUTO_INCREMENT - keeps ids
-- portable across per-tenant instances without collision. Junction
-- tables use a plain surrogate AUTO_INCREMENT id instead, exactly like
-- EspoCRM's own junction tables.
--
-- Validated against a real MariaDB 10.11.14 instance, including a
-- negative test that the CHECK constraint below rejects a violation.
-- ============================================================
SET NAMES utf8mb4;

-- ------------------------------------------------------------
-- 1. ENTITY CATALOG
-- Seeded with the 6 fixed entities of this phase. Exists so that
-- role_permission / role_permission_field reference a real catalog
-- instead of a closed ENUM - Phase 2's Entity Manager only needs to
-- INSERT a row here for a new custom entity, never migrate the
-- permission tables.
-- ------------------------------------------------------------
CREATE TABLE xplaya_entity_type (
    name       VARCHAR(100) NOT NULL,
    is_custom  TINYINT(1)   NOT NULL DEFAULT 0, -- 0 = fixed in code (Phase 1), 1 = created by the Entity Manager (Phase 2)
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_entity_type (name, is_custom) VALUES
    ('User', 0), ('Team', 0), ('Role', 0), ('Label', 0),
    ('Task', 0), ('RecordActivity', 0);

-- ------------------------------------------------------------
-- 2. IDENTITY
-- ------------------------------------------------------------
CREATE TABLE xplaya_user (
    id            VARCHAR(24)  NOT NULL,
    name          VARCHAR(150) NOT NULL,
    email         VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NULL,       -- service-credential verifier hash today, future human password hash
    -- Lookup half of the selector+verifier split - NULL
    -- for every regular user, populated only for user_type='service'. A
    -- unique index on this is what makes resolving a bearer token an
    -- indexed point lookup instead of a scan over every active credential.
    api_token_selector VARCHAR(40) NULL,
    user_type     ENUM('regular','service') NOT NULL DEFAULT 'regular',
    -- Eje aparte de user_type: user_type distingue humano vs
    -- credencial de servicio, esto distingue privilegio de administrador.
    -- Nunca editable via el CRUD generico (FieldVisibility::Internal en
    -- UserDefinition, igual que password_hash) - solo xplaya:user:set-admin.
    is_admin      TINYINT(1)   NOT NULL DEFAULT 0,
    is_active     TINYINT(1)   NOT NULL DEFAULT 1,
    -- Al subirla se cierran todas las sesiones de la persona.
    session_version INT        NOT NULL DEFAULT 0,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted       TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_email (email),
    UNIQUE KEY uq_user_api_token_selector (api_token_selector),
    KEY idx_user_deleted (deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_team (
    id          VARCHAR(24)  NOT NULL,
    name        VARCHAR(150) NOT NULL,
    description VARCHAR(500) NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted     TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_team_name (name),
    KEY idx_team_deleted (deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_role (
    id                        VARCHAR(24)  NOT NULL,
    name                      VARCHAR(100) NOT NULL,
    description               VARCHAR(500) NULL,
    is_synthetic              TINYINT(1)   NOT NULL DEFAULT 0, -- 1 = only assignable to user_type='service'
    grants_full_entity_access TINYINT(1)   NOT NULL DEFAULT 0, -- 1 = SchemaSynchronizer::createEntity() grants this role create/read/edit/delete='all' on every new entity automatically
    created_at                DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted                   TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_role_name (name),
    KEY idx_role_deleted (deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_user_role (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     VARCHAR(24) NOT NULL,
    role_id     VARCHAR(24) NOT NULL,
    assigned_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted     TINYINT(1)  NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_role (user_id, role_id),
    KEY idx_user_role_user (user_id),
    KEY idx_user_role_role (role_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Note on the unique key vs. soft delete: matches EspoCRM's own junction
-- tables exactly - `deleted` is NOT part of the unique key,
-- so re-linking a user and role that were previously unlinked must be an
-- UPDATE (deleted=0 on the existing row), never a blind INSERT. This is
-- an access-layer responsibility, not a database one.

CREATE TABLE xplaya_user_team (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     VARCHAR(24) NOT NULL,
    team_id     VARCHAR(24) NOT NULL,
    assigned_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted     TINYINT(1)  NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_team (user_id, team_id),
    KEY idx_user_team_user (user_id),
    KEY idx_user_team_team (team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 3. TEAM ASSIGNMENT FOR BUSINESS RECORDS - generic, EspoCRM-style
--
-- Confirmed against EspoCRM's own Account.json entityDefs: the "teams"
-- link is defined as {"type":"hasMany","entity":"Team",
-- "relationName":"entityTeam"} - ONE shared table for every entity's
-- team assignment, not a dedicated `account_team`/`contact_team`/
-- `task_team` per entity. Adopted here for the same reason EspoCRM
-- has it: a custom entity added later by the Entity Manager gets
-- team-based access control for free, with zero schema change,
-- superseding the per-entity link tables of the first draft of this schema.
-- ------------------------------------------------------------
CREATE TABLE xplaya_entity_team (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type VARCHAR(100) NOT NULL,  -- 'Account' | 'Contact' | 'Task' | ... (references xplaya_entity_type.name, no FK)
    entity_id   VARCHAR(24)  NOT NULL,
    team_id     VARCHAR(24)  NOT NULL,
    deleted     TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_entity_team (entity_type, entity_id, team_id),
    KEY idx_entity_team_entity (entity_type, entity_id),
    KEY idx_entity_team_team (team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 4. PERMISSION ENGINE (the centerpiece of this prototype)
-- ------------------------------------------------------------
CREATE TABLE xplaya_role_permission (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    role_id      VARCHAR(24) NOT NULL,
    entity_type  VARCHAR(100) NOT NULL,
    action       ENUM('create','read','edit','delete') NOT NULL,
    access_level ENUM('no','own','team','all') NOT NULL DEFAULT 'no',
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted      TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_role_permission (role_id, entity_type, action),
    KEY idx_role_permission_role (role_id),
    KEY idx_role_permission_entity (entity_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- ROLE-LEVEL PERMISSIONS - the third axis
--
-- The ones that hang off no entity at all: export, assignment, data
-- privacy, mass update... Key/value on purpose rather than columns on
-- `role`: the catalogue is expected to grow, and adding a parameter should
-- be inserting rows, not migrating a table - the same reasoning as
-- entity_type. An ABSENT row means "not set" and grants nothing: unlike a
-- field, which inherits from its entity, a role-level permission has no
-- enclosing scope to fall back to.
-- ------------------------------------------------------------
CREATE TABLE xplaya_role_permission_global (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    role_id     VARCHAR(24) NOT NULL,
    permission  VARCHAR(60) NOT NULL,  -- matches Xplaya\Core\Domain\Permission\GlobalPermission
    value       ENUM('no','team','all','yes') NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted     TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_role_permission_global (role_id, permission),
    KEY idx_role_permission_global_role (role_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_role_permission_field (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    role_id     VARCHAR(24) NOT NULL,
    entity_type VARCHAR(100) NOT NULL,
    field       VARCHAR(100) NOT NULL, -- validated against the static field registry in code, not a DB table
    can_read    TINYINT(1) NOT NULL DEFAULT 0, -- default-deny: undeclared means not visible
    can_edit    TINYINT(1) NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted     TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_role_permission_field (role_id, entity_type, field),
    KEY idx_role_permission_field_role (role_id),
    KEY idx_role_permission_field_entity (entity_type),
    CONSTRAINT chk_field_edit_implies_read CHECK (can_edit = 0 OR can_read = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Field-level security is a plain read/edit boolean per role, matching
-- EspoCRM exactly (confirmed via docs.espocrm.com/administration/
-- roles-management: "There are two options: yes and no" - no own/team/
-- all scoping at the field level, only at the entity/action level above).
-- The CHECK constraint is our own addition on top of that, not present
-- in EspoCRM's model - kept because it is cheap and closes a whole class
-- of inconsistent data even if something writes to this table directly.

-- ------------------------------------------------------------
-- 5. BUSINESS ENTITIES
-- Illustrative domain: a B2B client-management CRM with three
-- departments (Sales, Account Management, Finance) - see
-- database/seed_demo.sql for why this domain and not
-- the previous one.
-- ------------------------------------------------------------
CREATE TABLE xplaya_task (
    id               VARCHAR(24)  NOT NULL,
    name             VARCHAR(200) NOT NULL,
    description      TEXT NULL,
    status           VARCHAR(100) NOT NULL DEFAULT 'not_started',
    date_end         DATETIME NULL,
    -- Generic polymorphic attachment - matches EspoCRM's Task.parent field
    -- exactly (type=linkParent, columns parentType/parentId, confirmed
    -- against EspoCRM's own Task.json). This is the ONLY relation
    -- mechanism a Task uses to attach to an Account or a Contact - there
    -- is no dedicated account_task / contact_task table, on purpose.
    parent_type      VARCHAR(100) NULL,
    parent_id        VARCHAR(24)  NULL,
    -- Campos de tareas automaticas (ver la siembra de Task mas abajo).
    case_code        VARCHAR(100) NULL,
    quick_actions    JSON NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by_id    VARCHAR(24) NULL,
    modified_by_id   VARCHAR(24) NULL,
    assigned_user_id VARCHAR(24) NULL,
    deleted          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_task_parent (parent_type, parent_id, deleted),
    KEY idx_task_assigned_user (assigned_user_id, deleted),
    KEY idx_task_created_by (created_by_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- ------------------------------------------------------------
-- 7. SCHEMA CATALOG - "camino instantaneo" only: entity and
-- field definitions written and read exclusively by Admin\SchemaSynchronizer
-- (create entity, add an instant field). No queue, no type changes yet.
-- Not exposed by the generic API or governed by role_permission in this
-- phase.
-- ------------------------------------------------------------
CREATE TABLE xplaya_entity_definition (
    id                    VARCHAR(24)  NOT NULL,
    name                  VARCHAR(100) NOT NULL,
    table_name            VARCHAR(64)  NOT NULL,
    supports_own_scope    TINYINT(1)   NOT NULL DEFAULT 0,
    supports_team_scope   TINYINT(1)   NOT NULL DEFAULT 0,
    -- Casi siempre 1: para una entidad creada de una, es lo
    -- mismo que ya implicaba is_ready. Cobra sentido para una fila de
    -- EXTENSION - una entidad de EntityRegistry (Account, Contact, Task,
    -- User, Team, Role) que un administrador habilitó explícitamente para
    -- aceptar campos nuevos (SchemaSynchronizer::enableCustomization()) -
    -- y que se puede revocar (setCustomizable(false)) sin borrar los
    -- campos ya agregados.
    is_customizable       TINYINT(1)   NOT NULL DEFAULT 1,
    -- (B039) Si true, el listado de esta entidad manda directo a
    -- "Editar" en vez de "Ver" al hacer click en un registro. Solo
    -- tiene efecto real para una entidad del Entity Manager (sin fila
    -- en EntityRegistry) - para una entidad de codigo personalizada,
    -- CompositeEntityMetaProvider descarta este valor y usa
    -- EntityDefinition::editableByDefault() de la clase en su lugar.
    edit_by_default       TINYINT(1)   NOT NULL DEFAULT 0,
    -- Si true, crear/modificar/borrar un registro de esta entidad deja una
    -- entrada en su historial de actividad (xplaya_record_activity). Como
    -- edit_by_default, solo rige para una entidad del Entity Manager: una
    -- entidad de codigo decide con EntityDefinition::recordsHistory().
    records_history       TINYINT(1)   NOT NULL DEFAULT 1,
    -- Solo para una entidad de codigo (Account, Task, Role...): lo que el
    -- administrador eligio en "Opciones" para pisar lo que dice la clase.
    -- NULL = seguir a la clase. Una entidad del Entity Manager no los usa:
    -- ahi mandan edit_by_default y records_history de arriba.
    edit_by_default_override   TINYINT(1) NULL,
    records_history_override   TINYINT(1) NULL,
    is_ready              TINYINT(1)   NOT NULL DEFAULT 0,
    created_at            DATETIME     NOT NULL,
    modified_at           DATETIME     NOT NULL,
    deleted               TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_entity_definition_name (name),
    UNIQUE KEY uq_entity_definition_table_name (table_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_field_definition (
    id                    VARCHAR(24)  NOT NULL,
    entity_definition_id  VARCHAR(24)  NOT NULL,
    logical_name          VARCHAR(100) NOT NULL,
    column_name           VARCHAR(64)  NOT NULL,
    field_type            VARCHAR(20)  NOT NULL,
    -- Pista de formato (Access\Meta\FieldFormat: 'phone'/'email'/'url'),
    -- NULL en la inmensa mayoria de los campos. Solo tiene sentido cuando
    -- field_type = 'string' - addField() lo valida, esta columna no lo
    -- impone (no hay CHECK ni FK a proposito, ver regla 8). No cambia el
    -- tipo de columna fisica: sigue siendo el mismo VARCHAR que cualquier
    -- otro String, solo afecta widget/render/validacion fuera de esta
    -- tabla.
    format                VARCHAR(20)  NULL,
    -- B035: plantilla de un campo `format = 'url'` (Access\Meta\
    -- FieldFormat::Link, renombrado desde "Url" - el valor de storage
    -- sigue siendo 'url' a proposito, ver el docblock del enum) que
    -- decide como se arma su link clickeable: 'mailto'/'tel'/'url'/
    -- 'whatsapp' (Access\Meta\LinkTemplate). NULL en cualquier campo que
    -- no sea Link, y tambien en un Link sembrado antes de B035 - cada
    -- consumidor lo trata como 'url' en ese caso (el comportamiento que
    -- ya tenia bajo el nombre "Web"). Sin CHECK ni FK a proposito, misma
    -- regla 8 que `format`.
    link_template         VARCHAR(20)  NULL,
    -- B035: expresion regular (sin delimitadores) que un valor PRESENTE
    -- debe cumplir para guardarse - Admin\SchemaSynchronizer::addField()
    -- la valida (que compile como regex) antes de escribirla, y solo la
    -- acepta cuando field_type es 'string' o 'text'. Ortogonal a
    -- `format`: un campo puede tener los dos a la vez
    -- (Access\RowMapper::toColumns() aplica las dos validaciones).
    -- NULL en la inmensa mayoria de los campos. Sin CHECK ni FK a
    -- proposito, misma regla 8 que `format`.
    validation_pattern    VARCHAR(255) NULL,
    -- B044: texto de ayuda opcional para este campo, mostrado en un icono
    -- "?" clickeable al lado de la etiqueta en el formulario de alta/edicion
    -- de un registro (Http\EntityFormFields::build()). A diferencia de
    -- format/link_template/validation_pattern, aplica a CUALQUIER field_type
    -- (no solo string/text) y se puede editar en cualquier momento despues de
    -- creado el campo (Admin\SchemaSynchronizer::editField()) - es metadata
    -- puramente cosmetica, sin ninguna implicancia de esquema/datos. Sin
    -- CHECK ni FK a proposito, misma regla 8 que el resto de esta tabla.
    help_text             VARCHAR(500) NULL,
    bool_icon             VARCHAR(20)  NULL,
    -- Expresion que calcula el valor por defecto de un registro NUEVO (puede
    -- buscar otro registro con lookup() y usar currentUser()); editable en
    -- cualquier momento. Sin CHECK ni FK a proposito, misma regla 8.
    default_expression    VARCHAR(500) NULL,
    -- Campo de solo lectura para las personas y las integraciones externas: el
    -- formulario no lo deja editar y un guardado externo que lo escriba se
    -- rechaza. El sistema (formulas y reglas automaticas) si lo escribe.
    read_only             TINYINT(1)   NOT NULL DEFAULT 0,
    -- B045: granularidad de un campo field_type = 'date' (Access\Meta\
    -- DatePrecision: 'full'/'month'), NULL en cualquier otro tipo y
    -- tambien en un Date sembrado antes de B045 - cada consumidor lo trata
    -- como 'full' en ese caso, mismo criterio que un Link sin plantilla se
    -- trata como LinkTemplate::Url. Las dos precisiones comparten la misma
    -- columna fisica DATE (el dia sigue guardado, siempre "01" para
    -- 'month') - esto solo decide el widget del formulario y que tan
    -- preciso es el texto mostrado en listado/detalle. Sin CHECK ni FK a
    -- proposito, misma regla 8 que el resto de esta tabla.
    date_precision        VARCHAR(10)  NULL,
    -- Columnas de un campo 'matrix' (JSON: lista de {name,label,type}); NULL en cualquier otro tipo.
    matrix_columns        JSON         NULL,
    -- 1 = la matriz funciona como botones de accion (filas = acciones).
    matrix_actions        TINYINT(1)   NOT NULL DEFAULT 0,
    -- B034: nombre de OTRA entidad de la que este campo Lista saca sus
    -- opciones en vivo (lookup dinamico contra sus registros), en vez del
    -- catalogo estatico de xplaya_field_enum_value. NULL en la inmensa
    -- mayoria de los campos, y solo tiene sentido cuando field_type =
    -- 'enum' - Admin\SchemaSynchronizer::setFieldEnumSource() lo valida,
    -- esta columna no lo impone (sin CHECK ni FK, regla 8). Mutuamente
    -- excluyente con el catalogo estatico: Schema\DbEntityMetaProvider
    -- ignora las filas de xplaya_field_enum_value de un campo que tenga
    -- esto seteado, en vez de borrarlas - asi que apagar la fuente (volver
    -- a NULL) revive el catalogo manual tal cual estaba, sin perder nada.
    enum_source_entity    VARCHAR(60)  NULL,
    nullable              TINYINT(1)   NOT NULL DEFAULT 1,
    default_value         VARCHAR(255) NULL,
    -- "Requerido" es una regla de NEGOCIO, deliberadamente
    -- separada de `nullable`/`default_value` de arriba (que describen la
    -- columna física y el DDL). La hace cumplir Access\RowMapper -
    -- required=1 con la columna física todavía anulable es un estado
    -- normal y esperado, no una inconsistencia. required_default nunca
    -- pasa por addColumn()/modifyColumn() (nunca es un DEFAULT de
    -- columna), así que puede tener valor incluso en field_type = 'text'
    -- o 'enum', que jamás podrían tener un default_value real.
    required              TINYINT(1)   NOT NULL DEFAULT 0,
    required_default      VARCHAR(255) NULL,
    is_personal_data      TINYINT(1)   NOT NULL DEFAULT 0,
    is_ready              TINYINT(1)   NOT NULL DEFAULT 0,
    -- Fase 2: true una vez que change-field-type contrajo el
    -- campo viejo tras el backfill. FieldVisibility::Deprecated ya excluia
    -- este caso del Layout desde antes de que existiera una fila que lo
    -- produjera - ver DbEntityMetaProvider::toMeta().
    deprecated            TINYINT(1)   NOT NULL DEFAULT 0,
    created_at            DATETIME     NOT NULL,
    modified_at           DATETIME     NOT NULL,
    deleted               TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_field_definition_logical (entity_definition_id, logical_name),
    UNIQUE KEY uq_field_definition_column (entity_definition_id, column_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- B007: catalogo de valores de un campo field_type = 'enum' administrado.
-- Independiente de field_definition a proposito (mismo criterio que
-- entity_formula/entity_layout): field_definition_id no es una FK (regla 8,
-- sin llaves foraneas) - la integridad ("este valor es de verdad de un
-- campo Enum") es responsabilidad de Admin\SchemaSynchronizer, no de la
-- base.
--
-- "value" es lo que efectivamente se guarda en la columna del campo (el
-- mismo VARCHAR(100) que SchemaGateway::sqlTypeFor() ya usa para
-- FieldType::Enum - deliberadamente NO un ENUM(...) nativo de MySQL/
-- MariaDB, para que agregar/borrar/renombrar un valor del catalogo nunca
-- dispare un ALTER TABLE) - inmutable una vez creado, igual que el nombre
-- logico de un campo (regla 11): la unica columna que se puede corregir
-- despues es "label". uq_field_enum_value se mantiene incluso sobre una
-- fila borrada (deleted=1) - mismo trade-off ya aceptado en
-- uq_field_definition_logical: un valor borrado no se puede volver a dar
-- de alta con el mismo "value" para ese campo.
-- ------------------------------------------------------------
CREATE TABLE xplaya_field_enum_value (
    id                    VARCHAR(24)  NOT NULL,
    field_definition_id   VARCHAR(24)  NOT NULL,
    value            VARCHAR(100) NOT NULL,
    label                 VARCHAR(200) NOT NULL,
    -- Color opcional del valor, '#RRGGBB' (uno de los 5 predefinidos o uno
    -- personalizado); NULL = sin color. Solo presentacion.
    color                 VARCHAR(7)   NULL,
    -- Orden de aparicion en el <select> - el orden en que se agregaron,
    -- sin reordenado todavia.
    sort_order            INT          NOT NULL DEFAULT 0,
    created_at            DATETIME     NOT NULL,
    modified_at           DATETIME     NOT NULL,
    deleted               TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_field_enum_value (field_definition_id, value),
    KEY idx_field_enum_value_field (field_definition_id, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Fase 2 de SchemaSynchronizer: cambio de tipo de un campo
-- vía expand-and-contract. Una fila por cada llamada a changeFieldType() -
-- el rastro que BackfillFieldBatchHandler retoma en cada lote y que
-- jobStatus()/xplaya:schema:job-status leen para mostrar progreso.
--
-- El estado lo gobierna Infrastructure/SchemaJobStateMachine, un
-- Symfony\Component\Workflow\StateMachine real (pending -> running ->
-- applied|failed) - esta columna es storage, la maquina de estados vive
-- en PHP, no en un CHECK de MySQL.
-- ------------------------------------------------------------
-- ------------------------------------------------------------
-- Campos calculados: un solo script por entidad, independiente de
-- xplaya_entity_definition a proposito - alcanza a CUALQUIER entidad que
-- EntityMetaProviderInterface reconozca, de codigo o de base, gestionada
-- o no. Se evalua TANTO al crear como al guardar (B032) - antes habia dos
-- scripts separados (formula_on_create/formula_on_update), pedido en vivo
-- de Cristian: eliminar la opcion "al crear" y correr siempre el mismo
-- script en cualquiera de los dos eventos, para no tener que duplicar la
-- misma formula en dos cajas. Cada linea no vacia del script es
-- "campoLogico: expresion" - la expresion la evalua
-- Access/Contract/FormulaEvaluatorInterface (Symfony ExpressionLanguage
-- restringido, nunca PHP libre).
-- ------------------------------------------------------------
CREATE TABLE xplaya_entity_formula (
    entity_name        VARCHAR(100) NOT NULL,
    formula             TEXT         NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_relation_definition (
    id                  VARCHAR(24)  NOT NULL,
    -- El lado "muchos" de la relacion: la entidad que se lleva la
    -- columna FK. En un Uno a Muchos "Account tiene muchos Contact",
    -- many_entity = 'Contact', one_entity = 'Account'.
    many_entity         VARCHAR(100) NOT NULL,
    one_entity          VARCHAR(100) NOT NULL,
    -- Nombre logico de la relacion vista desde many_entity (BelongsTo,
    -- p. ej. 'account') - el campo FK que provisionField() agrega en
    -- many_entity se llama '{belongs_to_name}Id', la misma convencion por
    -- nombre que ya usa SymfonyFormulaEvaluator::resolveRelated().
    belongs_to_name     VARCHAR(100) NOT NULL,
    -- Nombre logico de la relacion vista desde one_entity (HasMany,
    -- p. ej. 'contacts') - sin columna propia, solo metadata.
    has_many_name       VARCHAR(100) NOT NULL,
    -- Columna fisica agregada a la tabla de many_entity, explicita a
    -- proposito (igual que field_definition.column_name) en vez de
    -- derivada de belongs_to_name - TableNaming no hace esa conversion.
    -- NULL para una fila 'ManyToMany' (B004, mas abajo) - esa forma no
    -- agrega ninguna columna FK a ningun lado. Para una fila 'OneToOne'
    -- (B005) SI hay columna, igual que 'ManyToOne' - la diferencia entre
    -- las dos vive solo en un UNIQUE KEY dinamico sobre esta misma columna
    -- (Admin\SchemaSynchronizer::createOneToOneRelation() ->
    -- SchemaGatewayInterface::addUniqueKey(), una ALTER TABLE por relacion,
    -- nunca declarado aca porque no hay una columna fija a la que aplique).
    fk_column           VARCHAR(64)  NULL,
    -- B004: 'ManyToOne' (insert() - belongs_to_name/has_many_name/
    -- fk_column con su significado de siempre) o 'ManyToMany'
    -- (insertManyToMany() - fk_column queda NULL, via_table se completa,
    -- belongs_to_name/has_many_name pasan a significar "nombre de la
    -- relacion visto desde many_entity/one_entity", sin que ninguno de los
    -- dos sea realmente el lado "muchos" - el par no tiene orden real).
    -- B005: tambien 'OneToOne' (insertOneToOne() - misma forma que
    -- 'ManyToOne', mas el UNIQUE KEY dinamico de arriba; el lado
    -- one_entity/has_many_name recibe RelationType::HasOne en vez de
    -- HasMany en CompositeEntityMetaProvider::buildAll()).
    relation_type       VARCHAR(20)  NOT NULL DEFAULT 'ManyToOne',
    -- B004: nombre LOGICO (sin prefijo, igual que entity_definition.table_name)
    -- de la tabla puente dedicada que createManyToManyRelation() creó para
    -- esta relación - NULL para una fila 'ManyToOne'.
    via_table           VARCHAR(64)  NULL,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted             TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
    -- B005: hasta acá había un UNIQUE KEY uq_relation_definition_pair
    -- (many_entity, one_entity) - a lo sumo una relación por par de
    -- entidades, en cualquier orden. Se sacó para permitir self-relations
    -- con más de un nombre (many_entity = one_entity, p. ej. "padre" y
    -- "revisor" sobre la misma entidad) y, de paso, cualquier segunda
    -- relación entre el mismo par - ver migraciones/73 y
    -- Admin\SchemaSynchronizer::createRelation()/createManyToManyRelation().
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- TASK: personalizacion (caseCode / status)
-- Task es una entidad de codigo; aca se le abre la personalizacion (la misma
-- fila de extension que SchemaSynchronizer::enableCustomization() deja) y se
-- le siembran dos campos, con la forma exacta que addField() habria dejado:
--   - caseCode:  texto corto que identifica de que se trata la tarea
--                ('approve_discount'); lo fija la regla que la crea y es lo
--                que su uniqueBy compara para no duplicarla.
--   - status:    estado de la tarea, con su lista de valores.
-- ------------------------------------------------------------
INSERT INTO xplaya_entity_definition
    (id, name, table_name, supports_own_scope, supports_team_scope, is_customizable, edit_by_default, is_ready, created_at, modified_at, deleted)
VALUES
    ('ed-task', 'Task', 'task', 1, 1, 1, 0, 1, NOW(), NOW(), 0);

INSERT INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted)
VALUES
    ('fd-task-case-code',      'ed-task', 'caseCode', 'case_code',      'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    -- status: el campo del codigo (TaskDefinition) se reemplaza por esta fila,
    -- asi que su lista de valores se administra desde "Valores".
    ('fd-task-status',   'ed-task', 'status',   'status',   'enum',   NULL, 0, 'not_started', 0, NULL, 0, 1, 0, NOW(), NOW(), 0);

INSERT INTO xplaya_field_enum_value
    (id, field_definition_id, value, label, color, sort_order, created_at, modified_at, deleted)
VALUES
    ('fev-task-st-not-started', 'fd-task-status', 'not_started', 'Sin iniciar', '#667382', 1, NOW(), NOW(), 0),
    ('fev-task-st-in-progress', 'fd-task-status', 'in_progress', 'En curso',    '#4299e1', 2, NOW(), NOW(), 0),
    ('fev-task-st-completed',   'fd-task-status', 'completed',   'Completada',  '#2fb344', 3, NOW(), NOW(), 0),
    ('fev-task-st-deferred',    'fd-task-status', 'deferred',    'Pospuesta',   '#f59f00', 4, NOW(), NOW(), 0),
    ('fev-task-st-overdue',     'fd-task-status', 'overdue',     'Atrasada',    '#d63939', 5, NOW(), NOW(), 0);

-- ------------------------------------------------------------
-- 5d. MONEDA - catalogo de monedas (B036)
-- Entidad de negocio NUEVA, sembrada directo aca (nunca por consola/UI)
-- con la MISMA forma exacta que Admin\SchemaSynchronizer::createEntity()
-- habria dejado si un administrador la hubiera creado desde
-- /admin/schema - mismo criterio que Account/Contact en la seccion 5c de
-- arriba, salvo que esta nunca existio como clase *Definition escrita a
-- mano: nace ya como entidad del Entity Manager. is_custom=1 en
-- xplaya_entity_type (a diferencia de Account/Contact/Task, que quedan en
-- 0 por ser del set fijo original) porque asi es exactamente como
-- SchemaGateway::insertEntityTypeCatalogRow() marca una entidad creada por
-- el Entity Manager - Moneda es una en todo sentido, simplemente ya viene
-- puesta de fabrica en vez de requerir que Cristian la cree a mano.
--
-- supports_own_scope=0, supports_team_scope=0: un catalogo de referencia
-- compartido, no un registro de negocio con dueno/equipo - mismo criterio
-- que Label (Schema/Definition/LabelDefinition::supportsOwnScope()/
-- supportsTeamScope(), las dos false).
--
-- Campos de negocio, ademas de name/detail (que todo createEntity()
-- siembra siempre, ver el docblock de ese metodo):
--   - codigo: codigo ISO 4217 u otro identificador corto ('CLP', 'USD').
--   - tasaConversion: cuantas unidades de la MONEDA BASE (la que
--     xplaya_system_setting.base_currency_id senale en cada momento)
--     equivalen a 1 unidad de ESTA moneda. Para la moneda que hoy es la
--     base, el valor de referencia es 1 - nada en el motor lo fuerza
--     (regla 8, sin CHECK/trigger), es una convencion que el
--     administrador mantiene a mano por ahora.
-- ------------------------------------------------------------
CREATE TABLE xplaya_moneda (
    id               VARCHAR(24)   NOT NULL,
    name             VARCHAR(255)  NULL,
    detail           TEXT          NULL,
    codigo           VARCHAR(255)  NULL,
    tasa_conversion  DECIMAL(18,8) NULL,
    simbolo          VARCHAR(10)   NULL,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by_id    VARCHAR(24)   NULL,
    modified_by_id   VARCHAR(24)   NULL,
    deleted          TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_entity_type (name, is_custom) VALUES ('Moneda', 1);

INSERT INTO xplaya_entity_definition
    (id, name, table_name, supports_own_scope, supports_team_scope, is_customizable, is_ready, created_at, modified_at, deleted)
VALUES
    ('ed-moneda', 'Moneda', 'moneda', 0, 0, 1, 1, NOW(), NOW(), 0);

-- created_at escalonado a proposito, un segundo por fila: SchemaGateway::
-- findReadyFields() ordena "ORDER BY created_at ASC, id ASC", y con las
-- cuatro filas en el mismo NOW() el desempate quedaria en manos del id
-- (alfabetico: codigo, detail, name, tasa) - name dejaria de ser
-- listFields[0], rompiendo la convencion que relationLabels()/
-- enumSourceOptions()/EntityPickerSearchController ya asumen en todo el
-- motor (la etiqueta de un registro es SIEMPRE su primer campo de
-- listado). Escalonar el timestamp deja el orden de alta explicito, igual
-- que si un administrador hubiera creado estos cuatro campos uno detras
-- del otro desde /admin/schema.
INSERT INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted)
VALUES
    ('fd-moneda-name',   'ed-moneda', 'name',           'name',            'string',  NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-moneda-detail', 'ed-moneda', 'detail',         'detail',          'text',    NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 1 SECOND), DATE_ADD(NOW(), INTERVAL 1 SECOND), 0),
    ('fd-moneda-codigo', 'ed-moneda', 'codigo',         'codigo',          'string',  NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 2 SECOND), DATE_ADD(NOW(), INTERVAL 2 SECOND), 0),
    ('fd-moneda-tasa',   'ed-moneda', 'tasaConversion', 'tasa_conversion', 'decimal', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 3 SECOND), DATE_ADD(NOW(), INTERVAL 3 SECOND), 0),
    ('fd-moneda-simbolo', 'ed-moneda', 'simbolo',      'simbolo',         'string',  NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 4 SECOND), DATE_ADD(NOW(), INTERVAL 4 SECOND), 0);

-- ------------------------------------------------------------
-- 5e. CONFIGURACION GENERAL DEL SISTEMA (B036)
-- Fila UNICA (id fijo en 1, nunca una por instalacion multi-tenant: este
-- proyecto no es multi-tenant) de valores GLOBALES del sistema,
-- independiente de xplaya_entity_definition a proposito (esto no es una
-- entidad, no tiene ACL, no aparece en /admin/schema) - Admin\
-- SystemSettingsAdministrator es el unico punto de lectura/escritura,
-- expuesto por SystemSettingsPageController en /admin/settings
-- ("Configuracion general").
--
-- base_currency_id: la moneda base del sistema - una referencia (sin FK,
-- regla 8) a xplaya_moneda.id. NULL es un estado valido ("todavia no se
-- configuro ninguna") - PdoSystemSettingGateway::findBaseCurrencyId()
-- devuelve null en ese caso, nunca inventa un default en el motor.
--
-- B045 sumo las primeras dos columnas nuevas desde B036 - date_format/
-- time_format (Access\Meta\DateDisplayFormat/TimeDisplayFormat). Idioma,
-- cantidad de decimales, formato de moneda, zona horaria, separador de
-- miles/decimales - lo que Cristian menciono para mas adelante - se siguen
-- sumando de a una, cada una con su propio ALTER TABLE (regla 15) cuando
-- se implementen, nunca como un blob JSON generico: mismo criterio que el
-- resto del motor (FieldDefinition, DetailLayout) de columnas tipadas
-- explicitas en vez de una bolsa de claves/valores sin forma.
-- ------------------------------------------------------------
CREATE TABLE xplaya_system_setting (
    id                TINYINT UNSIGNED NOT NULL DEFAULT 1,
    base_currency_id  VARCHAR(24) NULL,
    -- B045: NULL es "sin configurar" - a diferencia de base_currency_id,
    -- Admin\SystemSettingsAdministrator::getDateFormat()/getTimeFormat()
    -- SI inventan un default (Ymd/H24) para estas dos en vez de dejar
    -- listado/detalle sin nada que mostrar - ver su docblock.
    date_format       VARCHAR(10) NULL,
    time_format       VARCHAR(10) NULL,
    time_zone         VARCHAR(64) NULL,
    ai_provider       VARCHAR(20) NULL,
    ai_model          VARCHAR(100) NULL,
    ai_api_key        VARCHAR(1000) NULL,
    storage_driver VARCHAR(10) NULL,
    storage_bucket VARCHAR(200) NULL,
    storage_region VARCHAR(60) NULL,
    storage_endpoint VARCHAR(255) NULL,
    storage_access_key VARCHAR(255) NULL,
    storage_secret VARCHAR(1000) NULL,
    storage_prefix VARCHAR(100) NULL,
    file_max_mb SMALLINT UNSIGNED NULL,
    file_extensions VARCHAR(255) NULL,
    scheduler_last_tick DATETIME NULL,
    logo_light_key VARCHAR(200) NULL,
    logo_dark_key VARCHAR(200) NULL,
    favicon_key VARCHAR(200) NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_schema_job (
    id                       VARCHAR(24)  NOT NULL,
    entity_definition_id     VARCHAR(24)  NOT NULL,
    old_field_definition_id  VARCHAR(24)  NOT NULL,
    new_field_definition_id  VARCHAR(24)  NOT NULL,
    status                   VARCHAR(20)  NOT NULL DEFAULT 'pending',
    rows_total               INT          NULL,
    rows_processed           INT          NOT NULL DEFAULT 0,
    last_processed_id        VARCHAR(24)  NULL,
    error_message            TEXT         NULL,
    created_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted                  TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Symfony Lock: almacen de Symfony\Component\Lock\Store\PdoStore
-- sobre la misma conexion PDO del motor (xplaya.pdo), para serializar
-- operaciones concurrentes de SchemaSynchronizer. Nombres de columna y de
-- tabla son los que PdoStore espera - ver services.yaml, donde db_table
-- se fija a este nombre. No la toca ningun otro codigo del motor.
-- ------------------------------------------------------------
CREATE TABLE xplaya_lock_keys (
    key_id         VARCHAR(64) NOT NULL,
    key_token      VARCHAR(44) NOT NULL,
    key_expiration INTEGER UNSIGNED NOT NULL,
    PRIMARY KEY (key_id)
) COLLATE utf8mb4_bin, ENGINE = InnoDB;

-- ------------------------------------------------------------
-- Control de migraciones (xplaya:migrate): que archivos de
-- database/migraciones/ ya corrio esta instancia. Una instalacion nueva
-- parte de este archivo ya en su forma final, asi que despues de cargarlo
-- hay que correr `xplaya:migrate --baseline` una sola vez.
-- ------------------------------------------------------------
CREATE TABLE xplaya_migration (
    name       VARCHAR(190) NOT NULL,
    checksum   CHAR(64)     NOT NULL,
    applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (name)
) ENGINE = InnoDB;

-- ------------------------------------------------------------
-- 7. DATA PRIVACY AUDIT LOG
-- Who viewed or anonymized personal data on which record, and when.
-- Deliberately insert-only: no `deleted` column, unlike every other table
-- in this schema - an audit trail that can be edited or soft-deleted is
-- not an audit trail. `fields` is a comma-joined list of the logical field
-- names actually affected by that one operation (a partial anonymize -
-- some fields skipped for lack of field-edit permission - still logs only
-- the fields it actually touched).
-- ------------------------------------------------------------
CREATE TABLE xplaya_data_privacy_log (
    id          VARCHAR(24)  NOT NULL,
    entity_type VARCHAR(100) NOT NULL,
    entity_id   VARCHAR(24)  NOT NULL,
    action      VARCHAR(20)  NOT NULL, -- 'view' | 'anonymize'
    fields      TEXT         NOT NULL,
    user_id     VARCHAR(24)  NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_data_privacy_log_entity (entity_type, entity_id),
    KEY idx_data_privacy_log_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 7b. HISTORIAL DE ACTIVIDAD
-- Que le paso a un registro: se creo, se modifico, se borro, o alguien (una
-- persona o una automatizacion) lo comento. Solo se agrega, nunca se
-- reescribe; el borrado es logico. El vinculo con el registro es
-- polimorfico (parent_type/parent_id), igual que Task.parent. Sin llaves
-- foraneas, a proposito. No es una entidad: se escribe desde DataAccess y
-- se lee desde el detalle de un registro, solo si el actor puede leerlo.
--   kind: created | updated | deleted | comment | automation_comment
--   changed_fields: JSON con los nombres (nunca los valores) de los campos
--     que cambio un 'updated'.
--   rule_id: la regla automatica que origino la entrada, si fue una.
-- ------------------------------------------------------------
CREATE TABLE xplaya_record_activity (
    id             VARCHAR(24)  NOT NULL,
    parent_type    VARCHAR(100) NOT NULL,
    parent_id      VARCHAR(24)  NOT NULL,
    kind           VARCHAR(20)  NOT NULL,
    actor_user_id  VARCHAR(24)  NOT NULL,
    rule_id        VARCHAR(24)  NULL,
    body           TEXT         NULL,
    changed_fields TEXT         NULL,
    created_at     DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    deleted        TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_record_activity_parent (parent_type, parent_id, deleted, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 8. LABELS / i18n
-- Etiquetas administrables desde el CRUD generico (Schema\Definition\
-- LabelDefinition, igual patron que xplaya_role): que texto mostrar para
-- una entidad, un campo o una relacion, por idioma. Reemplaza el
-- mecanismo placeholder anterior (Resources/i18n/{locale}/*.json,
-- que nunca tuvo logica de resolucion) por uno real y editable desde el
-- navegador, sin deploy - ver Access/LabelResolver y Http/Labels.
--
-- label_key sigue la convencion de Http\Labels: el nombre de entidad a
-- secas ('Account') para el singular, '{Entity}.plural' para el plural, y
-- '{Entity}.{field}' para un campo o relacion puntual
-- ('Account.creditLimit'). No hay columna de "rubro/contexto" separada a
-- proposito: cada instancia de xPlaya ya es de un solo cliente,
-- asi que el contenido de esta tabla EN esa instancia ya es su
-- vocabulario - dos clientes con rubros distintos son, sencillamente, dos
-- instalaciones con dos xplaya_label distintas. Lo unico que sí necesita
-- ser una dimension real de la fila es `locale`, para el selector de
-- idioma (Http\LocaleContext).
-- ------------------------------------------------------------
CREATE TABLE xplaya_label (
    id          VARCHAR(24)  NOT NULL,
    label_key   VARCHAR(150) NOT NULL,
    locale      VARCHAR(10)  NOT NULL,
    label       VARCHAR(500) NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted     TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_label_key_locale (label_key, locale),
    KEY idx_label_deleted (deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 9. MENU DE NAVEGACION
-- Que aparece en el sidebar, en que orden, agrupado como que, visible u
-- oculto - antes era una lista fija a mano en _app_layout.html.twig
-- (se fue llenando item por item con el tiempo); ahora vive en esta
-- tabla y se administra desde /admin/menu (Http\MenuBuilder arma el arbol
-- que la plantilla termina pintando, ver ese docblock).
--
-- Dos niveles nada mas, a proposito: un item kind='group' nunca lleva
-- parent_id (no hay grupos dentro de grupos - "Administración" es el unico
-- que existe hoy), y un item 'entity'/'route' vive en el nivel superior
-- (parent_id NULL) o dentro de UN grupo puntual. arrastrar-y-soltar en la
-- pantalla de admin nunca mueve un item de un grupo a otro, solo reordena
-- dentro de la misma lista (MenuGatewayInterface::reorder() reflleja eso:
-- siempre un solo parent_id a la vez).
--
-- kind determina que otras columnas importan:
--   'group'  - label_key/label_default/icon nada mas. Sin entity_type,
--              route_name ni active_route_prefix.
--   'entity' - entity_type obligatorio (el nombre que
--              EntityMetaProviderInterface reconoce). label_key/label_default
--              son el fallback si Http\Labels no tiene una traduccion
--              sembrada para "{entity_type}.plural" - mismo patron que ya
--              usaba _app_layout.html.twig a mano.
--   'route'  - route_name obligatorio (un nombre de ruta de Symfony que ya
--              existe, sin parametros dinamicos - "Inicio" y "Entidades"
--              son los dos unicos casos hoy). active_route_prefix es
--              opcional: si la ruta activa tiene subrutas propias (como
--              xplaya_admin_schema_entity_detail bajo "Entidades"), se
--              guarda el prefijo comun para que el resaltado de "activo"
--              las reconozca a todas: si se deja NULL, se compara contra
--              route_name a secas.
--   'link'   - url obligatoria: una URL cualquiera, interna
--              (empieza con "/") o externa ("http(s)://..."), que no
--              corresponde a ninguna entidad ni ruta de Symfony. Sin
--              entity_type, route_name ni active_route_prefix - nunca se
--              marca "activo" (Http\MenuBuilder::isActive()).
--
-- requires_admin repite is_granted('ROLE_ADMIN') en dato en vez de en
-- codigo: administrar el menu no puede, a su vez, exigir el mismo Symfony
-- que este item gatea (seria circular), asi que Http\MenuBuilder lo
-- chequea a mano por fila al armar el arbol.
--
-- SchemaSynchronizer::createEntity() llama a
-- MenuGatewayInterface::appendEntityItem() al final (mismo
-- espiritu que el alta automatica de permisos y de name/detail): una
-- entidad nueva nace con un item de menu visible, de nivel superior, en
-- vez de quedar invisible hasta que alguien la agregue a mano.
-- ------------------------------------------------------------
CREATE TABLE xplaya_menu_item (
    id                   VARCHAR(24)  NOT NULL,
    parent_id            VARCHAR(24)  NULL,
    kind                 ENUM('group', 'entity', 'route', 'link') NOT NULL,
    entity_type          VARCHAR(100) NULL,
    route_name           VARCHAR(100) NULL,
    active_route_prefix  VARCHAR(100) NULL,
    url                  VARCHAR(500) NULL,
    label_key            VARCHAR(150) NOT NULL,
    label_default        VARCHAR(100) NOT NULL,
    icon                 VARCHAR(60)  NOT NULL,
    requires_admin       TINYINT(1)   NOT NULL DEFAULT 0,
    visible              TINYINT(1)   NOT NULL DEFAULT 1,
    sort_order           INT          NOT NULL DEFAULT 0,
    created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted              TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_menu_item_parent (parent_id, sort_order),
    KEY idx_menu_item_deleted (deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 10. LAYOUTS ADMINISTRABLES DE DETALLE/FORMULARIO
--
-- Un JSON por entidad con el arbol de filas y celdas que un administrador
-- armo arrastrando campos en la pantalla de edicion de layout -
-- independiente de xplaya_entity_definition a proposito, mismo criterio
-- que xplaya_entity_formula: alcanza por igual a una entidad de codigo
-- (Account, Contact, Task...) y a una creada por el usuario, sin exigirle
-- a la primera una fila en una tabla que hoy es solo de Fase 2.
--
-- El contenido de `layout` es un array de filas, cada fila un array de
-- celdas, cada celda un campo o un separador, con un ancho en doceavos
-- (grid de 12 unidades, igual que las clases col-* de Bootstrap/Tabler):
--
--   [
--     { "cells": [ { "type": "field", "name": "name", "width": 12 } ] },
--     { "cells": [
--         { "type": "field", "name": "industry", "width": 6 },
--         { "type": "field", "name": "website", "width": 6 }
--     ] }
--   ]
--
-- Se lee y se escribe siempre entero, nunca fila por fila
-- (Access/Contract/LayoutGatewayInterface). Una entidad sin fila aca se ve
-- exactamente como si esta tabla no existiera - una columna, un campo por
-- fila, en el orden de Access/Meta/Layout::$detailFields - el fallback lo
-- arma Access/Meta/DetailLayout::fallbackFrom(), nunca esta tabla ni
-- ninguna plantilla.
-- ------------------------------------------------------------
CREATE TABLE xplaya_entity_layout (
    entity_name  VARCHAR(100) NOT NULL,
    layout       JSON         NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Dependencia dinamica de campos: reglas "este campo solo se muestra / es
-- obligatorio cuando aquel campo tiene tal valor". Independiente de
-- xplaya_entity_definition (igual que entity_formula/entity_layout):
-- alcanza por igual a una entidad de codigo y a una creada por el usuario.
-- Las reglas de una entidad se leen y reemplazan siempre enteras
-- (Access/Contract/FieldDependencyGatewayInterface).
-- ------------------------------------------------------------
CREATE TABLE xplaya_field_dependency (
    id                VARCHAR(24)  NOT NULL,
    entity_name       VARCHAR(100) NOT NULL,
    target_field      VARCHAR(60)  NOT NULL,
    effect            VARCHAR(10)  NOT NULL,
    controller_field  VARCHAR(60)  NOT NULL,
    operator          VARCHAR(10)  NOT NULL,
    `values`          JSON         NULL,
    created_at        DATETIME     NOT NULL,
    modified_at       DATETIME     NOT NULL,
    deleted           TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_field_dependency_entity (entity_name, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- B040: que columnas muestra la VISTA LISTA de una entidad, en que orden -
-- independiente de xplaya_entity_layout de arriba (ese es el layout de
-- DETALLE/formulario, un grid de 12 unidades; esto es apenas un array
-- ordenado de nombres de campo, sin ancho ni filas) e independiente de
-- xplaya_entity_definition, mismo criterio que entity_formula/
-- entity_layout - alcanza por igual a una entidad de codigo y a una
-- creada por el usuario (Access/Contract/ListLayoutGatewayInterface).
-- Una entidad sin fila aca sigue viendo la lista que ya tenia -
-- Access/Meta/Layout::$listFields tal cual la definio su *Definition de
-- codigo, o el conjunto fijo (todos los campos no deprecados) que
-- Schema/DbEntityMetaProvider arma para una entidad del Entity Manager -
-- el fallback lo arma Schema/CompositeEntityMetaProvider (no reemplazar
-- $listFields cuando esta tabla no tiene fila), nunca esta tabla ni
-- ninguna plantilla.
-- ------------------------------------------------------------
CREATE TABLE xplaya_entity_list_layout (
    entity_name  VARCHAR(100) NOT NULL,
    columns      JSON         NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Campos que recorre el cuadro de busqueda del listado de una entidad
-- (array de nombres de campo). Una entidad sin fila usa
-- EntityMeta::searchFields por defecto. Sin FK, tabla propia.
-- ------------------------------------------------------------
CREATE TABLE xplaya_entity_search_layout (
    entity_name  VARCHAR(100) NOT NULL,
    fields       JSON         NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- B041: que columnas muestra la tabla COMPACTA de una entidad cuando
-- aparece como HIJO en la vista de un padre (panel de registros
-- relacionados, EntityDetailPageController::relatedSections()) - pedido
-- de Cristian: "Agrega otra configuracion para layout/smallList. Esta es
-- la que se muestra en la vista de la entidad Padre". Misma forma que
-- xplaya_entity_list_layout de arriba (array ordenado de nombres de
-- campo, sin ancho ni filas), tabla propia, independiente de
-- xplaya_entity_list_layout (esa es la vista lista PROPIA de la entidad)
-- y de xplaya_entity_definition (Access/Contract/SmallListLayoutGatewayInterface).
-- Una entidad sin fila aca usa el default automatico que
-- Access/Meta/EntityMeta ya resuelve sola: EntityMeta::DEFAULT_SMALL_FIELDS
-- ('name', 'description') filtrado contra los campos reales de la
-- entidad, o Access/Meta/Layout::$smallListFields si su *Definition de
-- codigo declaro el suyo propio - el fallback lo arma EntityMeta, nunca
-- esta tabla ni ninguna plantilla.
-- ------------------------------------------------------------
CREATE TABLE xplaya_entity_small_list_layout (
    entity_name        VARCHAR(100) NOT NULL,
    columns             JSON         NOT NULL,
    -- B048: default GLOBAL, para cuando esta entidad aparece como hijo de
    -- CUALQUIER padre, de si el boton "Nuevo"/"Seleccionar registros
    -- relacionados" se muestra en el panel de registros relacionados -
    -- NULL (ninguna entidad configuro esto todavia) equivale a mostrado
    -- (Access/Meta/Layout::$smallListShowCreateButton/
    -- $smallListShowAttachButton). Una relacion padre-hijo especifica
    -- puede pisar esto desde xplaya_relation_button_layout, mas abajo.
    show_create_button  TINYINT(1)   NULL,
    show_attach_button  TINYINT(1)   NULL,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- B048, pedido de Cristian: "los botones ... son opcionales segun
-- contexto del proceso y relacion padre-hijo" - excepcion puntual por
-- (entidad PADRE, relacion) que pisa el default GLOBAL de arriba, "un
-- apartado aparte de la entidad" inspirado en el Layout Manager de
-- EspoCRM (Admin/SchemaSynchronizer::setRelationButtonLayout(), pantalla
-- layout/relations). Sin llave foranea hacia xplaya_relation_definition
-- (instruccion 8, y el mismo motivo que xplaya_entity_small_list_layout
-- no la tiene hacia xplaya_entity_definition): esa tabla solo tiene fila
-- para una relacion creada desde el Entity Manager, asi que una FK
-- dejaria afuera toda relacion declarada en codigo. NULL en ambas
-- columnas es "heredar" - a proposito nunca se persiste una fila con las
-- dos en NULL (Access/Infrastructure/Persistence/PdoRelationButtonLayoutGateway::
-- saveAll() borra esa fila en vez de guardarla).
-- ------------------------------------------------------------
CREATE TABLE xplaya_relation_button_layout (
    parent_entity       VARCHAR(100) NOT NULL,
    relation_name       VARCHAR(100) NOT NULL,
    show_create_button  TINYINT(1)   NULL,
    show_attach_button  TINYINT(1)   NULL,
    -- Panel visible en el detalle del padre (1 por defecto) y su posicion (NULL = orden natural).
    visible             TINYINT(1)   NOT NULL DEFAULT 1,
    sort_position       INT          NULL,
    -- Panel de hijos como grilla editable (0 = tabla de solo lectura).
    grid_edit           TINYINT(1)   NOT NULL DEFAULT 0,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (parent_entity, relation_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- B041: el arbol de filas/celdas del formulario COMPACTO que se usa
-- dentro del modal de crear/editar un hijo desde la vista de un padre
-- (EntityCreatePageController/EntityEditPageController cuando hay
-- parentContext) - pedido de Cristian: "Agrega otra configuracion para
-- layout/smallDetail. Esta es la que se muestra en la vista de la
-- entidad Padre en el modal para crear o editar". Misma forma que
-- xplaya_entity_layout de arriba, tabla propia, independiente de ese
-- (ese es el formulario de pantalla COMPLETA) y de
-- xplaya_entity_definition (Access/Contract/SmallDetailLayoutGatewayInterface).
-- Una entidad sin fila aca usa el mismo default automatico que
-- xplaya_entity_small_list_layout de arriba - un campo por fila, ancho
-- completo (Access/Meta/DetailLayout::fallbackFromFieldNames()).
-- ------------------------------------------------------------
CREATE TABLE xplaya_entity_small_detail_layout (
    entity_name  VARCHAR(100) NOT NULL,
    layout       JSON         NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Moneda: "codigo" (CLP, USD, ...) pasa a ser listFields[0] en vez de
-- "name" (Peso Chileno, Dolar estadounidense, ...) - pedido explicito de
-- Cristian, "usa el codigo para mostrar en las opciones". listFields[0]
-- es, desde B040, el campo que representa un registro en cualquier otro
-- lado que necesite una etiqueta corta (el selector de moneda de un
-- Campo tipo Moneda, B034; el <select> de moneda base en "Configuracion
-- general"; cualquier futura relacion BelongsTo a Moneda) - reordenar acá
-- cambia esa etiqueta en TODOS esos lugares a la vez, no solo en la vista
-- lista de /entities/Moneda. "detail" (texto libre) queda fuera de la
-- lista, mismo criterio que AccountDefinition excluye "description" de la
-- suya.
INSERT INTO xplaya_entity_list_layout (entity_name, columns, created_at, modified_at) VALUES
    ('Moneda', '["codigo","name","tasaConversion"]', NOW(), NOW());


-- ------------------------------------------------------------
-- 5f. PARAMETRO - valores que el administrador fija y las reglas leen
-- Entidad de negocio sembrada igual que Moneda (seccion 5d): la forma exacta
-- que Admin\SchemaSynchronizer::createEntity() habria dejado. Guarda cifras
-- y textos que una regla compara en vez de llevarlas escritas dentro de su
-- condicion ("descuento maximo sin aprobacion", "stock minimo"): se cambian
-- desde /entities/Parameter sin tocar la regla. Una regla lee un valor con
-- lookup('Parameter', {code: 'descuentoMaximo'}, 'value').
--
--   - name:  nombre legible del parametro.
--   - code:  identificador estable que usan las reglas; no lo cambies una
--            vez que una regla lo nombra.
--   - value: texto; una comparacion numerica lo trata como numero cuando
--            parece uno.
--   - detail: para que sirve.
--
-- Sin alcance propio ni de equipo (catalogo compartido, como Label y
-- Moneda) y editable por defecto: el listado manda directo a Editar.
-- ------------------------------------------------------------
CREATE TABLE xplaya_parameter (
    id               VARCHAR(24)   NOT NULL,
    name             VARCHAR(255)  NULL,
    detail           TEXT          NULL,
    code             VARCHAR(255)  NULL,
    value            VARCHAR(255)  NULL,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by_id    VARCHAR(24)   NULL,
    modified_by_id   VARCHAR(24)   NULL,
    deleted          TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_entity_type (name, is_custom) VALUES ('Parameter', 1);

INSERT INTO xplaya_entity_definition
    (id, name, table_name, supports_own_scope, supports_team_scope, is_customizable, edit_by_default, is_ready, created_at, modified_at, deleted)
VALUES
    ('ed-parameter', 'Parameter', 'parameter', 0, 0, 1, 1, 1, NOW(), NOW(), 0);

-- created_at escalonado: name debe quedar primero para seguir siendo la
-- etiqueta del registro (mismo motivo que en Moneda, seccion 5d).
-- Los ids de campo llevan el nombre COMPLETO de la entidad (fd-parameter-*,
-- no fd-par-*): un prefijo corto puede coincidir con el de otra entidad
-- sembrada por SQL en la misma base, y un id repetido tumba el INSERT entero.
INSERT INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted)
VALUES
    ('fd-parameter-name',   'ed-parameter', 'name',   'name',   'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-parameter-detail', 'ed-parameter', 'detail', 'detail', 'text',   NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 1 SECOND), DATE_ADD(NOW(), INTERVAL 1 SECOND), 0),
    ('fd-parameter-code',  'ed-parameter', 'code',  'code',  'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 2 SECOND), DATE_ADD(NOW(), INTERVAL 2 SECOND), 0),
    ('fd-parameter-value',  'ed-parameter', 'value',  'value',  'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 3 SECOND), DATE_ADD(NOW(), INTERVAL 3 SECOND), 0);

INSERT INTO xplaya_entity_list_layout (entity_name, columns, created_at, modified_at) VALUES
    ('Parameter', '["name","code","value"]', NOW(), NOW());


-- ------------------------------------------------------------
-- Setup IA: historial de planes que terminaron de ejecutarse. Una fila por
-- plan completo; sin FK (regla 8). Solo lectura desde la interfaz.
-- ------------------------------------------------------------
CREATE TABLE xplaya_setup_plan_run (
    id           VARCHAR(24)  NOT NULL,
    module_name  VARCHAR(255) NULL,
    summary      VARCHAR(500) NOT NULL,
    plan_json    MEDIUMTEXT   NOT NULL,
    executed_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted      TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_setup_plan_run_executed_at (executed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Motor de reglas automáticas. Una regla dice, para una entidad y un evento,
-- qué condiciones se evalúan y qué acciones se ejecutan; el administrador
-- decide si corre dentro de la transacción del guardado ('atomic') o justo
-- después de confirmarlo ('eventual'). "conditions" y "actions" son JSON; su
-- forma la define y valida el motor, no la base. "origin" distingue las reglas
-- escritas a mano ('manual') de las que generó el agente de Setup IA
-- ('setupIa'). Sin FK (regla 8).
-- ------------------------------------------------------------
CREATE TABLE xplaya_automation_rule (
    id             VARCHAR(24)  NOT NULL,
    name           VARCHAR(150) NOT NULL,
    entity_name    VARCHAR(100) NOT NULL,
    event          VARCHAR(30)  NOT NULL,
    execution_mode VARCHAR(10)  NOT NULL DEFAULT 'atomic',
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    conditions     JSON         NOT NULL,
    actions        JSON         NOT NULL,
    origin         VARCHAR(20)  NOT NULL DEFAULT 'manual',
    sort_order     INT          NOT NULL DEFAULT 0,
    schedule       VARCHAR(100) NULL,
    repeat_policy  VARCHAR(10)  NOT NULL DEFAULT 'once',
    next_run_at    DATETIME     NULL,
    last_run_at    DATETIME     NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted        TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_automation_rule_lookup (entity_name, event, is_active, deleted),
    KEY idx_automation_rule_due (event, is_active, deleted, next_run_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Regla base del sistema: avisa al asignado de una tarea 15 minutos antes de
-- su fecha final (una sola vez por tarea; no avisa si ya esta completada o si
-- no tiene asignado ni fecha). Es una regla comun: el administrador puede
-- editarla, desactivarla o borrarla desde /admin/automations.
INSERT IGNORE INTO xplaya_automation_rule
    (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order,
     schedule, repeat_policy, next_run_at, created_at, modified_at, deleted)
VALUES
    ('rule-task-due-soon', 'Avisar 15 minutos antes del vencimiento de una tarea', 'Task', 'scheduled', 'eventual', 1,
     '[{"operator":"notEmpty","field":"dateEnd"},{"operator":"notEmpty","field":"assignedUserId"},{"operator":"notEquals","field":"status","value":"completed"},{"operator":"formula","expression":"diffMinutes(now(), dateEnd) >= 0 and diffMinutes(now(), dateEnd) <= 15"}]',
     '[{"type":"notify","to":{"assigned":true},"titleFormula":"''Tarea por vencer: '' ~ name","text":"Esta tarea vence en 15 minutos o menos. Abre el registro para revisarla.","email":false}]',
     'manual', 0, '* * * * *', 'once', UTC_TIMESTAMP(), NOW(), NOW(), 0);

-- Las otras reglas base de tareas: al asignarla, al quedar atrasada (solo lo
-- vencido en las ultimas 24 horas) y al completarse.
INSERT IGNORE INTO xplaya_automation_rule
    (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order,
     schedule, repeat_policy, next_run_at, created_at, modified_at, deleted)
VALUES
    ('rule-task-assigned', 'Avisar al asignar una tarea', 'Task', 'afterCreateOrUpdate', 'atomic', 1,
     '[{"operator":"notEmpty","field":"assignedUserId"},{"operator":"changed","field":"assignedUserId"},{"operator":"formula","expression":"assignedUserId != modifiedById"}]',
     '[{"type":"notify","to":{"assigned":true},"titleFormula":"''Tarea asignada: '' ~ name","text":"Te asignaron esta tarea. Abre el registro para revisarla.","email":false}]',
     'manual', 0, NULL, 'once', NULL, NOW(), NOW(), 0),
    ('rule-task-overdue', 'Avisar cuando una tarea queda atrasada', 'Task', 'scheduled', 'eventual', 1,
     '[{"operator":"notEmpty","field":"dateEnd"},{"operator":"notEquals","field":"status","value":"completed"},{"operator":"notEquals","field":"status","value":"deferred"},{"operator":"notEquals","field":"status","value":"overdue"},{"operator":"formula","expression":"diffMinutes(dateEnd, now()) > 0 and diffMinutes(dateEnd, now()) <= 1440"}]',
     '[{"type":"notify","to":{"assigned":true},"titleFormula":"''Tarea atrasada: '' ~ name","text":"La fecha final de esta tarea ya pasó y sigue pendiente. Abre el registro para revisarla.","email":false},{"type":"updateRecord","set":[{"field":"status","value":"overdue"}]}]',
     'manual', 0, '* * * * *', 'daily', UTC_TIMESTAMP(), NOW(), NOW(), 0),
    ('rule-task-completed', 'Avisar a quien creó la tarea cuando se completa', 'Task', 'afterUpdate', 'atomic', 1,
     '[{"operator":"formula","expression":"createdById != null and createdById != modifiedById and ((chosenAction(quickActions) == \\"complete\\" and chosenAction(previous(\\"quickActions\\")) != \\"complete\\") or (previous(\\"status\\") != \\"completed\\" and status == \\"completed\\" and chosenAction(quickActions) != \\"complete\\"))"}]',
     '[{"type":"notify","to":{"usersFormula":"createdById"},"titleFormula":"''Tarea completada: '' ~ name","text":"Una tarea que creaste quedó completada.","email":false}]',
     'manual', 0, NULL, 'once', NULL, NOW(), NOW(), 0);

-- Boton de accion base: Completada (ofrecerlo, completar y retirarlo).
INSERT IGNORE INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, nullable, is_personal_data, is_ready, deprecated,
     matrix_columns, matrix_actions, created_at, modified_at, deleted)
VALUES
    ('fd-task-quick-actions', 'ed-task', 'quickActions', 'quick_actions', 'matrix', 1, 0, 1, 0,
     '[{"name":"code","label":"Código","type":"text"},{"name":"label","label":"Etiqueta","type":"text"},{"name":"selected","label":"Elegida","type":"bool"},{"name":"color","label":"Color","type":"text"},{"name":"title","label":"Título","type":"text"}]', 1, NOW(), NOW(), 0);

INSERT IGNORE INTO xplaya_automation_rule
    (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order,
     schedule, repeat_policy, next_run_at, created_at, modified_at, deleted)
VALUES
    ('rule-task-complete-offer', 'Ofrecer el botón «Completada» en las tareas pendientes', 'Task', 'afterCreateOrUpdate', 'atomic', 1,
     '[{"operator":"notEquals","field":"status","value":"completed"},{"operator":"formula","expression":"previous(\\"status\\") == null or previous(\\"status\\") == \\"completed\\" or previous(\\"assignedUserId\\") != assignedUserId"}]',
     '[{"type":"updateRecord","set":[{"field":"quickActions","value":"[{\\"code\\":\\"complete\\",\\"label\\":\\"Completada\\",\\"color\\":\\"#2fb344\\"}]"}],"answerBy":{"usersFormula":"[assignedUserId, createdById]"}}]',
     'manual', 1, NULL, 'once', NULL, NOW(), NOW(), 0),
    ('rule-task-complete-answer', 'Completar la tarea al pulsar «Completada»', 'Task', 'afterUpdate', 'atomic', 1,
     '[{"operator":"notEquals","field":"status","value":"completed"},{"operator":"changed","field":"quickActions"},{"operator":"formula","expression":"chosenAction(quickActions) == \\"complete\\""}]',
     '[{"type":"updateRecord","set":[{"field":"status","value":"completed"}]}]',
     'manual', 2, NULL, 'once', NULL, NOW(), NOW(), 0),
    ('rule-task-complete-withdraw', 'Retirar el botón «Completada» de una tarea completada a mano', 'Task', 'afterUpdate', 'atomic', 1,
     '[{"operator":"changed","field":"status"},{"operator":"equals","field":"status","value":"completed"},{"operator":"formula","expression":"chosenAction(quickActions) == null"}]',
     '[{"type":"updateRecord","set":[{"field":"quickActions","value":""}]}]',
     'manual', 3, NULL, 'once', NULL, NOW(), NOW(), 0);

-- Una tarea atrasada que se reprograma deja de estarlo.
INSERT IGNORE INTO xplaya_automation_rule
    (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order,
     schedule, repeat_policy, next_run_at, created_at, modified_at, deleted)
VALUES
    ('rule-task-overdue-clear', 'Quitar el estado «Atrasada» al reprogramar una tarea', 'Task', 'afterUpdate', 'atomic', 1,
     '[{"operator":"changed","field":"dateEnd"},{"operator":"equals","field":"status","value":"overdue"},{"operator":"formula","expression":"dateEnd == null or diffMinutes(now(), dateEnd) > 0"}]',
     '[{"type":"updateRecord","set":[{"field":"status","value":"not_started"}]}]',
     'manual', 4, NULL, 'once', NULL, NOW(), NOW(), 0);

-- ------------------------------------------------------------
-- Plantillas de impresion: una o mas por entidad, con tres partes (cabecera,
-- cuerpo y pie) escritas en HTML con Twig, que se convierten a PDF. Las alturas
-- son los milimetros que cada pagina reserva arriba y abajo. Solo la edita un
-- administrador; no es una entidad del motor (sin ACL por fila). Sin FK (regla 8).
-- ------------------------------------------------------------
CREATE TABLE xplaya_print_template (
    id                VARCHAR(24)   NOT NULL,
    entity_name       VARCHAR(100)  NOT NULL,
    name              VARCHAR(150)  NOT NULL,
    header_html       MEDIUMTEXT    NULL,
    body              MEDIUMTEXT    NOT NULL,
    footer_html       MEDIUMTEXT    NULL,
    paper_size        VARCHAR(10)   NOT NULL DEFAULT 'A4',
    orientation       VARCHAR(10)   NOT NULL DEFAULT 'portrait',
    header_height     INT           NOT NULL DEFAULT 25,
    footer_height     INT           NOT NULL DEFAULT 20,
    file_name_pattern VARCHAR(150)  NULL,
    is_active         TINYINT(1)    NOT NULL DEFAULT 1,
    sort_order        INT           NOT NULL DEFAULT 0,
    created_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted           TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_print_template_entity (entity_name, is_active, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Conectores con sistemas externos: la direccion, la forma de autenticarse y
-- las operaciones con nombre que una regla puede pedir. La credencial va
-- cifrada en auth_secret y nunca se devuelve a ninguna pantalla. network
-- ('public' o 'private') la fija solo un administrador de la plataforma: decide
-- si el conector puede llegar a direcciones de la red interna. Sin FK (regla 8);
-- los nombres son unicos entre los no borrados, lo verifica la capa de
-- administracion.
-- ------------------------------------------------------------
CREATE TABLE xplaya_connector (
    id               VARCHAR(24)   NOT NULL,
    name             VARCHAR(60)   NOT NULL,
    label            VARCHAR(150)  NOT NULL,
    base_url         VARCHAR(500)  NOT NULL,
    network          VARCHAR(10)   NOT NULL DEFAULT 'public',
    auth_type        VARCHAR(20)   NOT NULL DEFAULT 'none',
    auth_header_name VARCHAR(100)  NULL,
    auth_username    VARCHAR(190)  NULL,
    auth_secret      TEXT          NULL,
    test_path        VARCHAR(300)  NULL,
    static_headers   TEXT          NULL,
    timeout_seconds  INT           NOT NULL DEFAULT 15,
    max_attempts     INT           NOT NULL DEFAULT 6,
    is_active        TINYINT(1)    NOT NULL DEFAULT 1,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted          TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_connector_name (name, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_connector_operation (
    id             VARCHAR(24)   NOT NULL,
    connector_id   VARCHAR(24)   NOT NULL,
    code           VARCHAR(60)   NOT NULL,
    label          VARCHAR(150)  NOT NULL,
    kind           VARCHAR(10)   NOT NULL DEFAULT 'call',
    method         VARCHAR(10)   NOT NULL,
    path_template  VARCHAR(500)  NOT NULL,
    query_template TEXT          NULL,
    body_template  TEXT          NULL,
    params         TEXT          NULL,
    success_codes  VARCHAR(100)  NULL,
    pull_config    TEXT          NULL,
    sort_order     INT           NOT NULL DEFAULT 0,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted        TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_connector_operation_connector (connector_id, code, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Cola de llamadas salientes: lo que la accion callConnector de una regla
-- encola y el despachador del cron envia. idempotency_key es unica: encolar
-- dos veces lo mismo es un no-op. seq da el orden de llegada, que se respeta
-- por conector y registro. Nunca guarda credenciales. Sin FK (regla 8).
-- ------------------------------------------------------------

CREATE TABLE xplaya_outbound_call (
    id              VARCHAR(24)   NOT NULL,
    seq             BIGINT        NOT NULL AUTO_INCREMENT,
    connector_id    VARCHAR(24)   NOT NULL,
    operation_code  VARCHAR(60)   NOT NULL,
    rule_id         VARCHAR(24)   NULL,
    entity_name     VARCHAR(100)  NOT NULL,
    record_id       VARCHAR(24)   NOT NULL,
    idempotency_key VARCHAR(100)  NOT NULL,
    request_path    VARCHAR(1000) NOT NULL,
    request_body    MEDIUMTEXT    NULL,
    on_success      TEXT          NULL,
    status          VARCHAR(10)   NOT NULL DEFAULT 'pending',
    attempts        INT           NOT NULL DEFAULT 0,
    next_attempt_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_until    DATETIME      NULL,
    http_status     INT           NULL,
    response_excerpt TEXT         NULL,
    error_message   TEXT          NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at     DATETIME      NULL,
    purged_at       DATETIME      NULL,
    deleted         TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_outbound_call_seq (seq),
    UNIQUE KEY uq_outbound_call_key (idempotency_key),
    KEY idx_outbound_call_due (status, next_attempt_at),
    KEY idx_outbound_call_record (connector_id, entity_name, record_id, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Lecturas programadas: horario, cursor e historial de lo que se trae
-- desde un sistema externo (operaciones de tipo 'pull').
-- ------------------------------------------------------------

CREATE TABLE xplaya_connector_pull_state (
    operation_id  VARCHAR(24)  NOT NULL,
    next_run_at   DATETIME     NOT NULL,
    cursor_value  VARCHAR(100) NULL,
    running_until DATETIME     NULL,
    last_run_at   DATETIME     NULL,
    PRIMARY KEY (operation_id),
    KEY idx_connector_pull_state_due (next_run_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_connector_pull_run (
    id              BIGINT        NOT NULL AUTO_INCREMENT,
    operation_id    VARCHAR(24)   NOT NULL,
    run_trigger     VARCHAR(10)   NOT NULL,
    status          VARCHAR(10)   NOT NULL,
    items_read      INT           NOT NULL DEFAULT 0,
    created_count   INT           NOT NULL DEFAULT 0,
    updated_count   INT           NOT NULL DEFAULT 0,
    unchanged_count INT           NOT NULL DEFAULT 0,
    warnings        INT           NOT NULL DEFAULT 0,
    errors          INT           NOT NULL DEFAULT 0,
    truncated       TINYINT(1)    NOT NULL DEFAULT 0,
    error_message   VARCHAR(2000) NULL,
    duration_ms     INT           NOT NULL DEFAULT 0,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted         TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_connector_pull_run_operation (operation_id, deleted, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Informes y tableros. Un informe es una definicion (entidad, tipo de grafico,
-- medidas, agrupacion, filtros) guardada como JSON porque siempre se lee y se
-- escribe entera. Un tablero es una pestana del inicio, asignada a roles, que
-- agrupa paneles; un panel tiene un "kind" (hoy solo "report") y una
-- configuracion JSON propia de ese tipo, asi que el mismo contenedor sirve a
-- otros tipos de panel. "report_placement" guarda donde se muestra un informe
-- fuera de un tablero (sobre un detalle o sobre un listado). Solo los edita un
-- administrador; no son entidades del motor (sin ACL por fila). Sin FK (regla 8).
-- ------------------------------------------------------------
CREATE TABLE xplaya_report (
    id          VARCHAR(24)  NOT NULL,
    name        VARCHAR(150) NOT NULL,
    entity_name VARCHAR(100) NOT NULL,
    definition  MEDIUMTEXT   NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted     TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_report_entity (entity_name, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_dashboard (
    id          VARCHAR(24)  NOT NULL,
    name        VARCHAR(150) NOT NULL,
    sort_order  INT          NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted     TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_dashboard_order (deleted, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_dashboard_role (
    dashboard_id VARCHAR(24) NOT NULL,
    role_id      VARCHAR(24) NOT NULL,
    deleted      TINYINT(1)  NOT NULL DEFAULT 0,
    PRIMARY KEY (dashboard_id, role_id),
    KEY idx_dashboard_role_role (role_id, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_dashboard_panel (
    id           VARCHAR(24)  NOT NULL,
    dashboard_id VARCHAR(24)  NOT NULL,
    kind         VARCHAR(30)  NOT NULL,
    config       MEDIUMTEXT   NOT NULL,
    sort_order   INT          NOT NULL DEFAULT 0,
    width        INT          NOT NULL DEFAULT 6,
    height       INT          NOT NULL DEFAULT 4,
    grid_x       INT          NULL,
    grid_y       INT          NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted      TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_dashboard_panel_dashboard (dashboard_id, deleted, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_report_placement (
    id          VARCHAR(24)  NOT NULL,
    report_id   VARCHAR(24)  NOT NULL,
    destination VARCHAR(20)  NOT NULL,
    entity_name VARCHAR(100) NOT NULL,
    sort_order  INT          NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted     TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_report_placement_lookup (entity_name, destination, deleted, sort_order),
    KEY idx_report_placement_report (report_id, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Configuracion base de las tareas: diseno del detalle, del formulario compacto
-- y de la lista, mas tres informes sobre la lista. No pisa un diseno ya guardado
-- ni duplica un informe con el mismo nombre.
INSERT IGNORE INTO xplaya_entity_layout (entity_name, layout, created_at, modified_at) VALUES
    ('Task', '[{"cells": [{"name": "name", "type": "field", "width": 4}, {"name": "status", "type": "field", "width": 4}]}, {"cells": [{"name": "dateEnd", "type": "field", "width": 4}, {"name": "parentId", "type": "field", "width": 4}, {"name": "assignedUserId", "type": "field", "width": 4}]}, {"cells": [{"name": "description", "type": "field", "width": 8}]}]', NOW(), NOW());

INSERT IGNORE INTO xplaya_entity_small_detail_layout (entity_name, layout, created_at, modified_at) VALUES
    ('Task', '[{"cells": [{"name": "name", "type": "field", "width": 4}, {"name": "status", "type": "field", "width": 4}]}, {"cells": [{"name": "dateEnd", "type": "field", "width": 4}, {"name": "parentId", "type": "field", "width": 4}, {"name": "assignedUserId", "type": "field", "width": 4}]}, {"cells": [{"name": "description", "type": "field", "width": 8}]}]', NOW(), NOW());

INSERT IGNORE INTO xplaya_entity_list_layout (entity_name, columns, created_at, modified_at) VALUES
    ('Task', '[{"field": "name", "link": true, "width": null}, {"field": "dateEnd", "link": false, "width": null}, {"field": "status", "link": false, "width": null}, {"field": "assignedUserId", "link": false, "width": null}, {"field": "parentId", "link": true, "width": null}]', NOW(), NOW());

INSERT IGNORE INTO xplaya_report (id, name, entity_name, definition)
    SELECT 'rep-task-summary', 'Resumen de tareas', 'Task', '{"chart":"kpi","measures":[{"alias":"Pendientes","function":"count","field":null,"fromField":null,"filters":{"status":["not_started","in_progress","deferred","overdue"]},"denominatorFilters":[]},{"alias":"Atrasadas","function":"count","field":null,"fromField":null,"filters":{"status":"overdue"},"denominatorFilters":[]},{"alias":"Cumplimiento","function":"ratio","field":null,"fromField":null,"filters":{"status":"completed"},"denominatorFilters":[]}],"groupBy":null,"groupGranularity":null,"seriesBy":null,"seriesGranularity":null,"filters":[],"periodField":"createdAt","limit":12,"format":"number","measureFormats":{"Cumplimiento":"percent"},"levels":[],"columns":[]}'
    FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM xplaya_report WHERE name = 'Resumen de tareas' AND deleted = 0);

INSERT IGNORE INTO xplaya_report_placement (id, report_id, destination, entity_name, sort_order)
    SELECT 'plc-task-summary', id, 'aboveList', 'Task', 1 FROM xplaya_report WHERE id = 'rep-task-summary';

INSERT IGNORE INTO xplaya_report (id, name, entity_name, definition)
    SELECT 'rep-task-status', 'Estado de tareas', 'Task', '{"chart":"pie","measures":[{"alias":"Tareas","function":"count","field":null,"fromField":null,"filters":[],"denominatorFilters":[]}],"groupBy":"status","groupGranularity":null,"seriesBy":null,"seriesGranularity":null,"filters":[],"periodField":"createdAt","limit":12,"format":"number","measureFormats":[],"levels":[{"field":"assignedUserId","granularity":null},{"field":"name","granularity":null}],"columns":[]}'
    FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM xplaya_report WHERE name = 'Estado de tareas' AND deleted = 0);

INSERT IGNORE INTO xplaya_report_placement (id, report_id, destination, entity_name, sort_order)
    SELECT 'plc-task-status', id, 'aboveList', 'Task', 2 FROM xplaya_report WHERE id = 'rep-task-status';

INSERT IGNORE INTO xplaya_report (id, name, entity_name, definition)
    SELECT 'rep-task-people', 'Pendientes por persona', 'Task', '{"chart":"stackedBar","measures":[{"alias":"Tareas","function":"count","field":null,"fromField":null,"filters":[],"denominatorFilters":[]}],"groupBy":"assignedUserId","groupGranularity":null,"seriesBy":"status","seriesGranularity":null,"filters":{"status":["not_started","in_progress","deferred","overdue"]},"periodField":"createdAt","limit":8,"format":"number","measureFormats":[],"levels":[{"field":"name","granularity":null}],"columns":[]}'
    FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM xplaya_report WHERE name = 'Pendientes por persona' AND deleted = 0);

INSERT IGNORE INTO xplaya_report_placement (id, report_id, destination, entity_name, sort_order)
    SELECT 'plc-task-people', id, 'aboveList', 'Task', 3 FROM xplaya_report WHERE id = 'rep-task-people';

-- ------------------------------------------------------------
-- Ayuda contextual: guias breves por pantalla que el usuario abre en un panel
-- lateral. Una fila por ayuda; "help_key" es su identidad (slug, unica). Los
-- pasos y los roles viajan como JSON porque siempre se leen y escriben enteros.
-- "origin" distingue lo que trajo un archivo semilla de lo creado a mano;
-- "seed_version" es la version del archivo del que vino y "local_version"
-- cuenta los guardados manuales (0 = sin ediciones). "entry_contexts" son los
-- contextos declarados a nivel de la ayuda; la tabla de contextos guarda la
-- union con los de cada paso, para buscar por pantalla con un indice. Solo la
-- edita quien tiene el permiso global helpManage; no es una entidad del motor
-- (sin ACL por fila). Sin FK (regla 8).
-- ------------------------------------------------------------
CREATE TABLE xplaya_help (
    id             VARCHAR(24)  NOT NULL,
    help_key       VARCHAR(60)  NOT NULL,
    title          VARCHAR(150) NOT NULL,
    summary        VARCHAR(300) NOT NULL DEFAULT '',
    roles          JSON         NOT NULL,
    entry_contexts JSON         NOT NULL,
    steps          JSON         NOT NULL,
    sort_order     INT          NOT NULL DEFAULT 0,
    next_key       VARCHAR(60)  NULL,
    origin         VARCHAR(10)  NOT NULL DEFAULT 'custom',
    seed_version   INT          NULL,
    local_version  INT          NOT NULL DEFAULT 0,
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted        TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_help_key (help_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_help_context (
    help_id VARCHAR(24) NOT NULL,
    context VARCHAR(120) NOT NULL,
    PRIMARY KEY (help_id, context),
    KEY idx_help_context_context (context)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Registro de ejecuciones de reglas. Una fila por (regla, registro, clave de
-- disparo): la clave única es lo que impide ejecutar dos veces el mismo
-- disparo. "rule_name" es una copia del nombre al momento de ejecutar, para
-- que el historial siga siendo legible aunque la regla se renombre o se
-- borre. En modo atómico la fila se escribe dentro de la transacción del
-- guardado, así que existe solo si el guardado se confirmó.
-- ------------------------------------------------------------
CREATE TABLE xplaya_automation_run (
    id             VARCHAR(24)   NOT NULL,
    rule_id        VARCHAR(24)   NOT NULL,
    rule_name      VARCHAR(150)  NOT NULL,
    entity_name    VARCHAR(100)  NOT NULL,
    record_id      VARCHAR(24)   NOT NULL,
    event          VARCHAR(30)   NOT NULL,
    execution_mode VARCHAR(10)   NOT NULL,
    trigger_key    VARCHAR(100)  NOT NULL,
    status         VARCHAR(10)   NOT NULL DEFAULT 'running',
    current_step   INT           NOT NULL DEFAULT 0,
    error_message  VARCHAR(1000) NULL,
    change_snapshot MEDIUMTEXT   NULL,
    started_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at    DATETIME      NULL,
    deleted        TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_automation_run_trigger (rule_id, record_id, trigger_key),
    KEY idx_automation_run_status (status, started_at),
    KEY idx_automation_run_record (entity_name, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Bloqueo de registros: mientras is_locked = 1, ninguna persona edita ni
-- borra el registro. Lo activan y desactivan las acciones lockRecord y
-- unlockRecord de las reglas automaticas. Desbloquear pone is_locked en 0
-- (no se borra la fila); sin llave foranea, como el resto del esquema.
-- ------------------------------------------------------------
CREATE TABLE xplaya_record_lock (
    entity_name   VARCHAR(100) NOT NULL,
    record_id     VARCHAR(24)  NOT NULL,
    is_locked     TINYINT(1)   NOT NULL DEFAULT 1,
    changed_by_id VARCHAR(24)  NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Campos autonumericos (folios). Un campo con format = 'autonumber' tiene aqui
-- su contador: el prefijo, los digitos del numero y el que recibira el proximo
-- registro. Se toma con un solo UPDATE (Infrastructure\Persistence\
-- PdoFieldSequenceGateway), asi que dos altas a la vez no reciben el mismo.
-- Sin llave foranea (regla 8): se une por (entity_name, field_name).
-- ------------------------------------------------------------
CREATE TABLE xplaya_field_sequence (
    entity_name VARCHAR(100)    NOT NULL,
    field_name  VARCHAR(100)    NOT NULL,
    prefix      VARCHAR(20)     NOT NULL DEFAULT '',
    pad_length  TINYINT UNSIGNED NOT NULL DEFAULT 6,
    next_number BIGINT UNSIGNED NOT NULL DEFAULT 1,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name, field_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- El actor "Sistema": con el que corren las reglas automáticas. Un usuario de
-- servicio sin contraseña ni token (nadie puede iniciar sesión con él), con un
-- rol sintético que tiene acceso total a todas las entidades del catálogo y el
-- permiso global de asignación. Va aquí y no en seed_demo.sql porque el motor lo
-- necesita en toda instalación. Las entidades que se creen después reciben su
-- acceso solas: el rol lleva grants_full_entity_access = 1. Debe ir AL FINAL,
-- después de que todas las entidades estén en xplaya_entity_type.
-- ------------------------------------------------------------
INSERT INTO xplaya_user (id, name, email, user_type)
VALUES ('user-system', 'Sistema', 'system@xplaya.invalid', 'service');

INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access)
VALUES ('role-system', 'Sistema', 'Rol del usuario Sistema, con el que corren las reglas automáticas. No se asigna a personas.', 1, 1);

INSERT INTO xplaya_user_role (user_id, role_id) VALUES ('user-system', 'role-system');

INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
SELECT 'role-system', et.name, a.action, 'all'
FROM xplaya_entity_type et
JOIN (SELECT 'create' AS action UNION SELECT 'read' UNION SELECT 'edit' UNION SELECT 'delete') a ON 1=1;

INSERT INTO xplaya_role_permission_global (role_id, permission, value) VALUES ('role-system', 'assignment', 'all');

-- ------------------------------------------------------------
-- Historial de actividad: las entidades de catalogo sembradas arriba no lo
-- llevan (ver records_history en xplaya_entity_definition).
-- ------------------------------------------------------------
UPDATE xplaya_entity_definition SET records_history = 0 WHERE name IN ('Moneda', 'Parameter');


-- ------------------------------------------------------------
-- Archivos subidos a un campo de tipo Archivo. Los bytes viven en el
-- almacenamiento configurado (servidor o S3), aqui solo los metadatos.
-- ------------------------------------------------------------
CREATE TABLE xplaya_file (
    id             VARCHAR(24)  NOT NULL,
    entity_name    VARCHAR(60)  NOT NULL,
    field_name     VARCHAR(60)  NOT NULL,
    record_id      VARCHAR(24)  NULL,
    original_name  VARCHAR(200) NOT NULL,
    mime_type      VARCHAR(150) NOT NULL,
    size_bytes     BIGINT UNSIGNED NOT NULL,
    storage_key    VARCHAR(200) NOT NULL,
    uploaded_by_id VARCHAR(24)  NOT NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted        TINYINT(1)   NOT NULL DEFAULT 0,
    deleted_at     DATETIME     NULL,
    PRIMARY KEY (id),
    KEY idx_file_record (entity_name, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Avisos a personas: bandeja interna y correo. Los escribe la accion de regla
-- "notify" en la misma transaccion del guardado; el cron del servidor envia
-- los correos con:  php bin/console xplaya:notification:send   (cada minuto)
-- ------------------------------------------------------------
CREATE TABLE xplaya_notification (
    id                 VARCHAR(24)  NOT NULL,
    user_id            VARCHAR(24)  NOT NULL,
    title              VARCHAR(190) NOT NULL,
    body               TEXT         NULL,
    entity_name        VARCHAR(100) NULL,
    record_id          VARCHAR(24)  NULL,
    rule_id            VARCHAR(24)  NULL,
    -- Una regla que dispara dos veces por el mismo guardado avisa una sola vez a cada persona.
    idempotency_key    CHAR(64)     NOT NULL,
    read_at            DATETIME     NULL,
    -- Correo: none = no se pidio; pending/failed esperan envio (email_next_at); sending lo tiene un envio en curso.
    email_status       ENUM('none','pending','sending','sent','failed','dead') NOT NULL DEFAULT 'none',
    email_attempts     INT          NOT NULL DEFAULT 0,
    email_next_at      DATETIME     NULL,
    email_locked_until DATETIME     NULL,
    email_error        VARCHAR(500) NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted            TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notification_key (idempotency_key),
    KEY idx_notification_user (user_id, deleted, read_at, created_at),
    KEY idx_notification_email (email_status, email_next_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reglas de seleccion (ver migraciones/127).
CREATE TABLE xplaya_selection_rule (
    id           VARCHAR(36)  NOT NULL,
    entity_name  VARCHAR(100) NOT NULL,
    name         VARCHAR(120) NOT NULL,
    -- Arbol Y/O de condiciones: {"op":"and","items":[{"field","operator","values"} | grupo]}
    conditions   JSON         NOT NULL,
    -- 1 = tambien se rechaza al guardar (API, importacion), no solo se oculta en el buscador
    enforce      TINYINT(1)   NOT NULL DEFAULT 1,
    is_default   TINYINT(1)   NOT NULL DEFAULT 0,
    deleted      TINYINT(1)   NOT NULL DEFAULT 0,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_selection_rule_entity (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eleccion por (entidad que elige, relacion). Sin fila = hereda la regla por defecto.
CREATE TABLE xplaya_selection_rule_relation (
    parent_entity  VARCHAR(100) NOT NULL,
    relation_name  VARCHAR(100) NOT NULL,
    mode           VARCHAR(10)  NOT NULL,
    rule_id        VARCHAR(36)  NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (parent_entity, relation_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Canales Meta: configuracion del modulo (una sola fila) y cola de eventos del webhook.
CREATE TABLE xplaya_channel_setting (
    id            TINYINT UNSIGNED NOT NULL DEFAULT 1,
    enabled       TINYINT(1)    NOT NULL DEFAULT 0,
    verify_token  VARCHAR(64)   NOT NULL DEFAULT '',
    app_secret    TEXT          NULL,
    page_token    TEXT          NULL,
    graph_version VARCHAR(10)   NOT NULL DEFAULT 'v27.0',
    lead_config   TEXT          NULL,
    agent_config  TEXT          NULL,
    modified_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_channel_setting (id) VALUES (1);

CREATE TABLE xplaya_channel_event (
    id              VARCHAR(24)     NOT NULL,
    seq             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind            VARCHAR(20)     NOT NULL,
    platform        VARCHAR(20)     NOT NULL,
    external_key    VARCHAR(80)     NOT NULL,
    person_key      VARCHAR(80)     NOT NULL,
    event_time      BIGINT          NOT NULL DEFAULT 0,
    payload         TEXT            NULL,
    status          VARCHAR(10)     NOT NULL DEFAULT 'pending',
    attempts        INT             NOT NULL DEFAULT 0,
    next_attempt_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_until    DATETIME        NULL,
    error_message   VARCHAR(500)    NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at     DATETIME        NULL,
    deleted         TINYINT(1)      NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_channel_event_seq (seq),
    UNIQUE KEY uq_channel_event_external (external_key),
    KEY idx_channel_event_due (status, next_attempt_at),
    KEY idx_channel_event_person (person_key, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_channel_conversation (
    id              VARCHAR(24)     NOT NULL,
    person_key      VARCHAR(80)     NOT NULL,
    platform        VARCHAR(20)     NOT NULL,
    sender_id       VARCHAR(100)    NOT NULL,
    record_id       VARCHAR(24)     NULL,
    status          VARCHAR(10)     NOT NULL DEFAULT 'agent',
    disclosed       TINYINT(1)      NOT NULL DEFAULT 0,
    last_inbound_at BIGINT          NOT NULL DEFAULT 0,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted         TINYINT(1)      NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_channel_conversation_person (person_key),
    KEY idx_channel_conversation_recent (last_inbound_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_channel_message (
    id              VARCHAR(24)     NOT NULL,
    seq             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    conversation_id VARCHAR(24)     NOT NULL,
    external_key    VARCHAR(80)     NOT NULL,
    direction       VARCHAR(3)      NOT NULL,
    body            TEXT            NULL,
    sent_at         DATETIME        NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted         TINYINT(1)      NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_channel_message_seq (seq),
    UNIQUE KEY uq_channel_message_external (external_key),
    KEY idx_channel_message_conversation (conversation_id, seq),
    KEY idx_channel_message_day (direction, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Enlaces de un solo uso para recuperar la contrasena. Se guarda el hash,
-- nunca el enlace.
-- ------------------------------------------------------------
CREATE TABLE xplaya_password_reset (
    token_hash CHAR(64)    NOT NULL,
    user_id    VARCHAR(24) NOT NULL,
    expires_at DATETIME    NOT NULL,
    used_at    DATETIME    NULL,
    created_at DATETIME    NOT NULL,
    PRIMARY KEY (token_hash),
    KEY idx_password_reset_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
