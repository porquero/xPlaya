-- ============================================================
-- xPlaya - Demo data: B2B client-management CRM (Account, Contact)
-- Departments: Sales, Account Management, Finance
-- Se carga despues de schema.sql y seed_base.sql. Solo para desarrollo y
-- pruebas: el instalador nunca lo ejecuta.
--
-- Covers the prototype's 3 validation requirements:
--   1) sensitive field with role-dependent visibility: account.credit_limit
--   2) a record belonging to more than one team at once: "andes-sur"
--   3) a user with more than one simultaneous role: "rocio"
-- ============================================================

-- ------------------------------------------------------------
-- CRM DE EJEMPLO: tablas y definiciones de Account y Contact
-- ------------------------------------------------------------
CREATE TABLE xplaya_account (
    id               VARCHAR(24)  NOT NULL,
    name             VARCHAR(255) NOT NULL,
    industry         VARCHAR(120) NULL,
    website          VARCHAR(255) NULL,
    credit_limit     DECIMAL(14,2) NULL, -- SAMPLE SENSITIVE FIELD - see role_permission_field / seed_demo.sql
    description      MEDIUMTEXT NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by_id    VARCHAR(24) NULL, -- audit only, never used for ACL by itself
    modified_by_id   VARCHAR(24) NULL,
    assigned_user_id VARCHAR(24) NULL, -- the ACL 'own' scope is resolved against THIS field, not created_by_id
    deleted          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_account_name (name, deleted),
    KEY idx_account_assigned_user (assigned_user_id, deleted),
    KEY idx_account_created_by (created_by_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_contact (
    id               VARCHAR(24)  NOT NULL,
    first_name       VARCHAR(100) NOT NULL,
    last_name        VARCHAR(100) NOT NULL,
    email            VARCHAR(190) NULL,
    phone            VARCHAR(40)  NULL,
    title            VARCHAR(120) NULL, -- job title at the account
    account_id       VARCHAR(24)  NULL, -- primary employer, single-valued (no FK)
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by_id    VARCHAR(24) NULL,
    modified_by_id   VARCHAR(24) NULL,
    assigned_user_id VARCHAR(24) NULL,
    deleted          TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_contact_account (account_id, deleted),
    KEY idx_contact_assigned_user (assigned_user_id, deleted),
    KEY idx_contact_created_by (created_by_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 5c. ACCOUNT Y CONTACT COMO ENTIDADES DE USUARIO
-- Account y Contact tenian tabla y columnas desde el dia uno (mas arriba,
-- seccion 5) pero CERO fila en xplaya_entity_definition - ni entidad de
-- codigo pura ni entidad administrable desde /admin/schema, "en el limbo".
-- Estas filas describen esas columnas YA EXISTENTES exactamente como
-- Admin\SchemaSynchronizer::createEntity()/addField() las habria dejado si
-- Account/Contact hubieran nacido por ahi en vez de por una clase *Definition
-- escrita a mano (que ya no existe - ver services.yaml) - mismo nullable/
-- is_personal_data que esa clase ya declaraba, nunca un ALTER TABLE, porque
-- la columna fisica ya esta.
--
-- 'name' y 'description' entran tambien, aunque son dos campos de Account
-- que Cristian no pidio migrar explicitamente: son los dos campos de
-- negocio que la vieja AccountDefinition ya declaraba y que quedarian
-- huerfanos (sin fila en field_definition, invisibles para editField()/
-- deleteField()) si se dejaran afuera de esta conversion.
--
-- La relacion Contact.account (BelongsTo) que ContactDefinition ya
-- declaraba se reconstruye acá con la MISMA columna fisica account_id -
-- de vuelta, sin ALTER TABLE. Se pierden, aceptado a proposito (decision de
-- Cristian): Account.contacts/Contact.accounts (Muchos a Muchos via
-- account_contact - la tabla y sus filas quedan intactas, solo deja de
-- estar declarada para el motor), Account.tasks/Contact.tasks (relacion
-- polimorfica - no existe hoy una forma administrada de declarar esa
-- forma), y la franja "Equipos" del detalle para estas dos entidades (el
-- alcance 'team' en si sigue vigente e igual de exigido: ScopeResolver lee
-- entity_team por supportsTeamScope, independiente de esta tabla).
-- ------------------------------------------------------------
INSERT INTO xplaya_entity_definition
    (id, name, table_name, supports_own_scope, supports_team_scope, is_customizable, is_ready, created_at, modified_at, deleted)
VALUES
    ('ed-account', 'Account', 'account', 1, 1, 1, 1, NOW(), NOW(), 0),
    ('ed-contact', 'Contact', 'contact', 1, 1, 1, 1, NOW(), NOW(), 0);

INSERT INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted)
VALUES
    ('fd-account-name',         'ed-account', 'name',        'name',         'string',  NULL, 0, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-account-industry',     'ed-account', 'industry',    'industry',     'string',  NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-account-website',      'ed-account', 'website',     'website',      'string',  NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-account-credit-limit', 'ed-account', 'creditLimit', 'credit_limit', 'decimal', NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-account-description',  'ed-account', 'description', 'description',  'text',    NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-contact-first-name',   'ed-contact', 'firstName',   'first_name',   'string',  NULL, 0, NULL, 0, NULL, 1, 1, 0, NOW(), NOW(), 0),
    ('fd-contact-last-name',    'ed-contact', 'lastName',    'last_name',    'string',  NULL, 0, NULL, 0, NULL, 1, 1, 0, NOW(), NOW(), 0),
    ('fd-contact-email',        'ed-contact', 'email',       'email',        'string',  NULL, 1, NULL, 0, NULL, 1, 1, 0, NOW(), NOW(), 0),
    ('fd-contact-phone',        'ed-contact', 'phone',       'phone',        'string',  NULL, 1, NULL, 0, NULL, 1, 1, 0, NOW(), NOW(), 0),
    ('fd-contact-title',        'ed-contact', 'title',       'title',        'string',  NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-contact-account-id',   'ed-contact', 'accountId',   'account_id',   'id',      NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0);

INSERT INTO xplaya_relation_definition
    (id, many_entity, one_entity, belongs_to_name, has_many_name, fk_column, created_at, modified_at, deleted)
VALUES
    ('rd-contact-account', 'Contact', 'Account', 'account', 'contacts', 'account_id', NOW(), NOW(), 0);

-- ------------------------------------------------------------
-- 6. DEDICATED MANY-TO-MANY RELATIONSHIP - Account <-> Contact
-- Real junction table (matches Cristian's own EspoCRM `account_contact`
-- dump exactly: surrogate id, no FK, unique pair, per-side index, plus
-- `deleted`) because this is a relationship between two SPECIFIC, known
-- entity types - not a cross-cutting concern like team assignment, so
-- it does not use the generic entity_type/entity_id mechanism.
-- ------------------------------------------------------------
CREATE TABLE xplaya_account_contact (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id  VARCHAR(24) NOT NULL,
    contact_id  VARCHAR(24) NOT NULL,
    role        VARCHAR(100) NULL, -- e.g. 'Decision Maker' - descriptive only, plays no part in ACL
    deleted     TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_account_contact (account_id, contact_id),
    KEY idx_account_contact_account (account_id),
    KEY idx_account_contact_contact (contact_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_entity_type (name, is_custom) VALUES ('Account', 0), ('Contact', 0);

-- El rol del sistema tiene acceso a toda entidad (ver schema.sql).
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
SELECT 'role-system', e.entity_type, a.action, 'all'
FROM (SELECT 'Account' AS entity_type UNION SELECT 'Contact') e
JOIN (SELECT 'create' AS action UNION SELECT 'read' UNION SELECT 'edit' UNION SELECT 'delete') a ON 1=1;

-- ------------------------------------------------------------
-- TEAMS (departments)
-- ------------------------------------------------------------
INSERT INTO xplaya_team (id, name, description) VALUES
    ('team-sales',    'Sales',             'New business and upsell to existing accounts'),
    ('team-actmgmt',  'Account Management','Ongoing relationship and commercial terms for existing clients'),
    ('team-finance',  'Finance',           'Credit terms, billing and financial oversight');

INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access) VALUES
    ('role-sales-rep',   'Sales Representative', 'Manages accounts and contacts within their team(s)', 0, 0),
    ('role-acct-mgr',    'Account Manager',      'Manages the ongoing commercial relationship, including credit terms', 0, 0),
    ('role-finance',     'Finance Analyst',      'Financial oversight across all accounts, read-only on business fields', 0, 0),
    ('role-integration', 'Integration Service',  'Synthetic role for service credentials (read-only, all)', 1, 0);

-- ------------------------------------------------------------
-- ROLE PERMISSIONS - entity x action x access_level
-- ------------------------------------------------------------

-- Sales Representative: team-scoped C/R/U on the 3 business entities, no delete
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
SELECT 'role-sales-rep', e.entity_type, a.action, 'team'
FROM (SELECT 'Account' AS entity_type UNION SELECT 'Contact' UNION SELECT 'Task') e
JOIN (SELECT 'create' AS action UNION SELECT 'read' UNION SELECT 'edit') a ON 1=1;

-- Account Manager: team-scoped full CRUD on the 3 business entities
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
SELECT 'role-acct-mgr', e.entity_type, a.action, 'team'
FROM (SELECT 'Account' AS entity_type UNION SELECT 'Contact' UNION SELECT 'Task') e
JOIN (SELECT 'create' AS action UNION SELECT 'read' UNION SELECT 'edit' UNION SELECT 'delete') a ON 1=1;

-- Finance Analyst: all-scope read on Account (needs to see every account, not just their team's)
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level) VALUES
    ('role-finance', 'Account', 'read', 'all'),
    ('role-finance', 'Task',    'read', 'all');

INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
SELECT 'role-admin', e.entity_type, a.action, 'all'
FROM (SELECT 'Account' AS entity_type UNION SELECT 'Contact') e
JOIN (SELECT 'create' AS action UNION SELECT 'read' UNION SELECT 'edit' UNION SELECT 'delete') a ON 1=1;

-- Integration Service: read-only, all, on the 3 business entities - this is the
-- credential a BI/dashboard tool would use, and it reaches this data ONLY
-- through the API/access layer, never with direct database credentials
-- (this closes the earlier open question
-- about how a dashboard tool is supposed to connect).
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
SELECT 'role-integration', e.entity_type, 'read', 'all'
FROM (SELECT 'Account' AS entity_type UNION SELECT 'Contact' UNION SELECT 'Task') e;

-- ------------------------------------------------------------
-- FIELD-LEVEL PERMISSIONS - only the EXCEPTIONS
--
-- A role granted an action on an entity reaches that entity's fields for
-- that action. This table is where the administrator takes a specific field
-- away from a specific role. Everything not listed here is inherited -
-- which is why adding a field to an entity does not mean revisiting every
-- role, and why removing one from a role is a deliberate, visible act.
--
-- The prototype's sensitive field, account.creditLimit, is denied to the
-- two roles that must not see it. Account Manager, Finance Analyst and
-- Administrator are absent from this list on purpose: they inherit it from
-- their permission on Account. Finance cannot edit it either - not because
-- of a row here, but because the role has no 'edit' action on Account at
-- all, and the entity gate is resolved before field security ever runs.
--
-- Note that a restriction must be declared on EVERY role that should not
-- see the field: roles merge permissively, so one silent role would grant
-- it back by inheritance.
-- ------------------------------------------------------------
INSERT INTO xplaya_role_permission_field (role_id, entity_type, field, can_read, can_edit) VALUES
    ('role-sales-rep',   'Account', 'creditLimit', 0, 0),
    ('role-integration', 'Account', 'creditLimit', 0, 0);

INSERT INTO xplaya_role_permission_global (role_id, permission, value) VALUES
    ('role-acct-mgr',    'assignment',  'team'),
    ('role-integration', 'assignment',  'no');
-- Sales Representative and Finance Analyst are absent on purpose: not set,
-- so they can only assign records to themselves.

-- ------------------------------------------------------------
-- USERS
-- ------------------------------------------------------------
INSERT INTO xplaya_user (id, name, email, user_type, password_hash, api_token_selector) VALUES
    ('user-matias',   'Matias Contreras',  'matias.contreras@example.com',  'regular', NULL, NULL),
    ('user-rocio',    'Rocio Fernandez',   'rocio.fernandez@example.com',   'regular', NULL, NULL),
    ('user-ignacio',  'Ignacio Bravo',     'ignacio.bravo@example.com',     'regular', NULL, NULL),
    ('user-camila',   'Camila Soto',       'camila.soto@example.com',       'regular', NULL, NULL),
    -- Demo service credential: password_hash holds the SHA-256
    -- verifier, api_token_selector the lookup half. The plaintext token
    -- below is checked into git on purpose - seed/demo data, not a real
    -- secret - so a manual curl test and ServiceCredentialAuthTest both
    -- have a known-good credential without provisioning one first. Never
    -- follow this pattern for anything touching real data.
    -- Plaintext: 0b2a7b64d426530f785a2875.b866f08b943fbae461ecf9e2a5c1d453848c49c34423d2736c13c468d40688e4
    ('user-svc-bi',   'svc-bi-dashboard',  'svc-bi-dashboard@example.com',  'service',
     'fcb924e7628489408ce934122c6ff841cb82d7a5b088bcbd2272dedfd8d1a456', '0b2a7b64d426530f785a2875');

-- Camila inicia sesion con la clave de desarrollo "1324" y es administradora
-- del sistema (acceso a /admin). Es clave de demostracion para una base de
-- desarrollo: nunca la uses en una instalacion real. Se fija aqui para que
-- recargar este seed (lo hacen las pruebas) no la pierda.
UPDATE xplaya_user
SET password_hash = '$2y$12$N.Wm6SwHYaAaPiaOyAXUQu0TosdDfBTzomOYKaTjT8IFh1BLItT86',
    is_admin = 1
WHERE id = 'user-camila';

-- ------------------------------------------------------------
-- USER_ROLE - the multi-role case lives here:
-- Rocio Fernandez = Sales Representative + Account Manager at once
-- ------------------------------------------------------------
INSERT INTO xplaya_user_role (user_id, role_id) VALUES
    ('user-matias',  'role-sales-rep'),
    ('user-rocio',   'role-sales-rep'),
    ('user-rocio',   'role-acct-mgr'),
    ('user-ignacio', 'role-finance'),
    ('user-camila',  'role-admin'),
    ('user-svc-bi',  'role-integration');

-- ------------------------------------------------------------
-- USER_TEAM
-- ------------------------------------------------------------
INSERT INTO xplaya_user_team (user_id, team_id) VALUES
    ('user-matias',  'team-sales'),
    ('user-rocio',   'team-sales'),
    ('user-rocio',   'team-actmgmt'),
    ('user-ignacio', 'team-finance');
-- Camila (Administrator) and the service user intentionally have no team:
-- their access_level is 'all', so team membership is irrelevant to them.

-- ------------------------------------------------------------
-- ACCOUNTS - the multi-team resource:
-- "Constructora Andes Sur SpA" is still being sold to (upsell, Sales) AND
-- actively managed for its ongoing commercial terms (Account Management) -
-- so it belongs to BOTH teams at once.
-- ------------------------------------------------------------
INSERT INTO xplaya_account (id, name, industry, website, credit_limit, assigned_user_id, created_by_id)
VALUES ('acct-andes-sur', 'Constructora Andes Sur SpA', 'Construction', 'https://andessur.example.com',
        15000000.00, 'user-rocio', 'user-rocio');

INSERT INTO xplaya_entity_team (entity_type, entity_id, team_id) VALUES
    ('Account', 'acct-andes-sur', 'team-sales'),
    ('Account', 'acct-andes-sur', 'team-actmgmt');

-- Contrast account: single team, no credit terms negotiated yet
INSERT INTO xplaya_account (id, name, industry, website, credit_limit, assigned_user_id, created_by_id)
VALUES ('acct-el-pilar', 'Ferreteria El Pilar Ltda.', 'Retail', 'https://elpilar.example.com',
        NULL, 'user-matias', 'user-matias');

INSERT INTO xplaya_entity_team (entity_type, entity_id, team_id) VALUES
    ('Account', 'acct-el-pilar', 'team-sales');

-- ------------------------------------------------------------
-- CONTACTS
-- ------------------------------------------------------------
INSERT INTO xplaya_contact (id, first_name, last_name, email, phone, title, account_id, assigned_user_id, created_by_id)
VALUES ('cont-javiera', 'Javiera', 'Munoz', 'javiera.munoz@andessur.example.com', '+56 9 1111 1111',
        'Procurement Lead', 'acct-andes-sur', 'user-rocio', 'user-rocio');

INSERT INTO xplaya_entity_team (entity_type, entity_id, team_id) VALUES
    ('Contact', 'cont-javiera', 'team-sales'),
    ('Contact', 'cont-javiera', 'team-actmgmt');

INSERT INTO xplaya_account_contact (account_id, contact_id, role)
VALUES ('acct-andes-sur', 'cont-javiera', 'Decision Maker');

INSERT INTO xplaya_contact (id, first_name, last_name, email, phone, title, account_id, assigned_user_id, created_by_id)
VALUES ('cont-bastian', 'Bastian', 'Herrera', 'bastian.herrera@elpilar.example.com', '+56 9 2222 2222',
        'General Manager', 'acct-el-pilar', 'user-matias', 'user-matias');

INSERT INTO xplaya_entity_team (entity_type, entity_id, team_id) VALUES
    ('Contact', 'cont-bastian', 'team-sales');

INSERT INTO xplaya_account_contact (account_id, contact_id, role)
VALUES ('acct-el-pilar', 'cont-bastian', 'Decision Maker');

-- ------------------------------------------------------------
-- TASKS - attached via the generic parent_type/parent_id mechanism only
-- (no dedicated account_task/contact_task table - this matches
-- EspoCRM's own Task.parent field exactly).
-- ------------------------------------------------------------
INSERT INTO xplaya_task (id, name, status, date_end, parent_type, parent_id, assigned_user_id, created_by_id)
VALUES ('task-followup', 'Post-sale follow-up call', 'not_started',
        DATE_ADD(NOW(), INTERVAL 7 DAY), 'Account', 'acct-andes-sur', 'user-rocio', 'user-rocio');

INSERT INTO xplaya_entity_team (entity_type, entity_id, team_id) VALUES
    ('Task', 'task-followup', 'team-sales'),
    ('Task', 'task-followup', 'team-actmgmt');

INSERT INTO xplaya_task (id, name, status, date_end, parent_type, parent_id, assigned_user_id, created_by_id)
VALUES ('task-credit-review', 'Review credit line', 'not_started',
        DATE_ADD(NOW(), INTERVAL 3 DAY), 'Account', 'acct-andes-sur', 'user-ignacio', 'user-ignacio');

INSERT INTO xplaya_entity_team (entity_type, entity_id, team_id) VALUES
    ('Task', 'task-credit-review', 'team-finance');

INSERT INTO xplaya_label (id, label_key, locale, label) VALUES
    ('lbl-acc-es',      'Account',                'es_ES', 'Cuenta'),
    ('lbl-acc-pl-es',   'Account.plural',         'es_ES', 'Cuentas'),
    ('lbl-acc-nm-es',   'Account.name',           'es_ES', 'Nombre de la cuenta'),
    ('lbl-acc-ind-es',  'Account.industry',       'es_ES', 'Industria'),
    ('lbl-acc-web-es',  'Account.website',        'es_ES', 'Sitio web'),
    ('lbl-acc-cl-es',   'Account.creditLimit',    'es_ES', 'Línea de crédito'),
    ('lbl-acc-desc-es', 'Account.description',    'es_ES', 'Descripción'),
    ('lbl-acc-au-es',   'Account.assignedUserId', 'es_ES', 'Usuario asignado'),
    ('lbl-acc-ca-es',   'Account.createdAt',      'es_ES', 'Creado el'),
    ('lbl-acc-ma-es',   'Account.modifiedAt',     'es_ES', 'Modificado el'),
    ('lbl-acc-en',      'Account',                'en_US', 'Account'),
    ('lbl-acc-pl-en',   'Account.plural',         'en_US', 'Accounts'),
    ('lbl-acc-nm-en',   'Account.name',           'en_US', 'Account Name'),
    ('lbl-acc-ind-en',  'Account.industry',       'en_US', 'Industry'),
    ('lbl-acc-web-en',  'Account.website',        'en_US', 'Website'),
    ('lbl-acc-cl-en',   'Account.creditLimit',    'en_US', 'Credit Limit'),
    ('lbl-acc-desc-en', 'Account.description',    'en_US', 'Description'),
    ('lbl-acc-au-en',   'Account.assignedUserId', 'en_US', 'Assigned User'),
    ('lbl-acc-ca-en',   'Account.createdAt',      'en_US', 'Created At'),
    ('lbl-acc-ma-en',   'Account.modifiedAt',     'en_US', 'Modified At'),
    ('lbl-con-pl-es', 'Contact.plural', 'es_ES', 'Contactos'),
    ('lbl-con-pl-en', 'Contact.plural', 'en_US', 'Contacts');

INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-account',        NULL,          'entity', 'Account',  NULL,                        NULL,                   'Account.plural',  'Cuentas',         'building',      0, 1, 1),
    ('menu-contact',        NULL,          'entity', 'Contact',  NULL,                        NULL,                   'Contact.plural',  'Contactos',       'address-book',  0, 1, 2);

-- ------------------------------------------------------------
-- MONEDAS Y CONFIGURACION GENERAL (B036)
--
-- Un default razonable para que la instalacion arranque funcional sin que
-- Cristian tenga que cargar una moneda a mano antes de nada: Peso Chileno,
-- puesta como moneda base desde el primer momento (Playa SPA opera en
-- Chile). tasa_conversion=1.00 porque, siendo la moneda base, 1 unidad de
-- ella equivale a 1 unidad de si misma - todo lo que se agregue despues
-- se carga desde /entities/Moneda (CRUD generico, sin pantalla propia:
-- "usar el manejo de entidades para anadir monedas") y se compara contra
-- esta.
-- ------------------------------------------------------------
INSERT INTO xplaya_moneda (id, name, detail, codigo, tasa_conversion, simbolo, created_at, modified_at, deleted) VALUES
    ('moneda-clp', 'Peso Chileno', NULL, 'CLP', 1.00, '$', NOW(), NOW(), 0);

INSERT INTO xplaya_system_setting (id, base_currency_id, created_at, modified_at) VALUES
    (1, 'moneda-clp', NOW(), NOW());

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-08bd40c7543007ad', 'Account', 'en_US', 'Account'),
    ('en-8daa783c7efdf0ea', 'Account.plural', 'en_US', 'Accounts'),
    ('en-4d3e0d61cbc1cb11', 'Account.name', 'en_US', 'Account name'),
    ('en-b5ed9a54dce20515', 'Account.industry', 'en_US', 'Industry'),
    ('en-c35e470abf31ef47', 'Account.website', 'en_US', 'Website'),
    ('en-d1bf79ff5abe41c2', 'Account.creditLimit', 'en_US', 'Credit limit'),
    ('en-703aa05b227b4a5c', 'Account.contacts', 'en_US', 'Contacts'),
    ('en-69821638cf56f9f1', 'Account.assignedUserId', 'en_US', 'Assigned user'),
    ('en-4059799c77c9d6cb', 'Account.createdAt', 'en_US', 'Created at'),
    ('en-53f46c1dfb12fdd3', 'Account.modifiedAt', 'en_US', 'Modified at'),
    ('en-4c33bdc0a65c8eac', 'Account.createdById', 'en_US', 'Created by'),
    ('en-05f73509a6bffa6c', 'Account.modifiedById', 'en_US', 'Modified by'),
    ('en-f3809a77153a6c09', 'Account.description', 'en_US', 'Description'),
    ('en-a6b731cff74e52fb', 'Account.teams', 'en_US', 'Teams'),
    ('en-c0ccca29743c1ec3', 'Account.tasks', 'en_US', 'Tasks'),
    ('en-bbaff12800505b22', 'Contact', 'en_US', 'Contact'),
    ('en-b48fc5e4e64378ed', 'Contact.plural', 'en_US', 'Contacts'),
    ('en-f0ed24573bcad799', 'Contact.firstName', 'en_US', 'First name'),
    ('en-b275e4fd1ae75862', 'Contact.lastName', 'en_US', 'Last name'),
    ('en-cff7d6d77697c9f6', 'Contact.email', 'en_US', 'Email'),
    ('en-2373d98b065c2524', 'Contact.phone', 'en_US', 'Phone'),
    ('en-220da38b53f55663', 'Contact.title', 'en_US', 'Job title'),
    ('en-28db83f2cd89aa8c', 'Contact.accountId', 'en_US', 'Account'),
    ('en-788f638f7ef0d98d', 'Contact.account', 'en_US', 'Account'),
    ('en-a369ed33995dfa17', 'Contact.assignedUserId', 'en_US', 'Assigned user'),
    ('en-27d9f8bca025c702', 'Contact.createdAt', 'en_US', 'Created at'),
    ('en-1db5001e09be99fb', 'Contact.modifiedAt', 'en_US', 'Modified at'),
    ('en-1da8eebf47672bdc', 'Contact.createdById', 'en_US', 'Created by'),
    ('en-1dec6b2169784de3', 'Contact.modifiedById', 'en_US', 'Modified by'),
    ('en-0b6e6c2128239ff7', 'Contact.teams', 'en_US', 'Teams'),
    ('en-49b9c90c624fadc6', 'Contact.tasks', 'en_US', 'Tasks');

-- Nombres en espanol de los contactos de demostracion.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-bbaff12800505b22', 'Contact', 'es_ES', 'Contacto'),
    ('es-f0ed24573bcad799', 'Contact.firstName', 'es_ES', 'Nombre'),
    ('es-b275e4fd1ae75862', 'Contact.lastName', 'es_ES', 'Apellido'),
    ('es-cff7d6d77697c9f6', 'Contact.email', 'es_ES', 'Correo'),
    ('es-2373d98b065c2524', 'Contact.phone', 'es_ES', 'Teléfono'),
    ('es-220da38b53f55663', 'Contact.title', 'es_ES', 'Cargo'),
    ('es-28db83f2cd89aa8c', 'Contact.accountId', 'es_ES', 'Cuenta'),
    ('es-788f638f7ef0d98d', 'Contact.account', 'es_ES', 'Cuenta'),
    ('es-a369ed33995dfa17', 'Contact.assignedUserId', 'es_ES', 'Usuario asignado'),
    ('es-27d9f8bca025c702', 'Contact.createdAt', 'es_ES', 'Creado el'),
    ('es-1db5001e09be99fb', 'Contact.modifiedAt', 'es_ES', 'Modificado el'),
    ('es-1da8eebf47672bdc', 'Contact.createdById', 'es_ES', 'Creado por'),
    ('es-1dec6b2169784de3', 'Contact.modifiedById', 'es_ES', 'Modificado por'),
    ('es-0b6e6c2128239ff7', 'Contact.teams', 'es_ES', 'Equipos'),
    ('es-49b9c90c624fadc6', 'Contact.tasks', 'es_ES', 'Tareas');
