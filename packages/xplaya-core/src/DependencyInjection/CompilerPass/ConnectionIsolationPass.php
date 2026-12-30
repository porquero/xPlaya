<?php

declare(strict_types=1);

namespace Xplaya\Core\DependencyInjection\CompilerPass;

use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Xplaya\Core\Access\Contract\DataAccessInterface;

/**
 * Makes "every read and write goes through DataAccess" a compile-time fact
 * instead of a rule in a document.
 *
 * We chose DBAL over Doctrine ORM, which means we gave up the ORM's
 * SQLFilter as a structural guarantee. This pass buys that guarantee back
 * from the other side: the database connection - and the raw PDO derived
 * from it - may only be injected into an explicit allowlist of services.
 * Wire it anywhere else and the container refuses to compile; the app does
 * not boot, no one reviews a pull request too fast, and nothing reaches
 * production able to query around the permission engine.
 *
 * SCOPE: only OUR services are policed - anything whose class lives under
 * Xplaya\ or App\, plus anything with an "xplaya." service id. Doctrine's
 * own plumbing (connection factory, schema manager, profiler collector,
 * console commands) holds the connection by definition and is none of this
 * pass's business; policing it would only mean an allowlist that grows with
 * every DoctrineBundle release and protects nothing.
 *
 * Adding a service to ALLOWED is a deliberate, visible act. That is the point.
 */
final class ConnectionIsolationPass implements CompilerPassInterface
{
    /**
     * Service ids allowed to receive a database handle, and why.
     *
     * @var array<string, string>
     */
    private const ALLOWED = [
        // The PDO handle itself, produced from the DBAL connection by
        // PdoFactory. It is the boundary, not a consumer.
        'xplaya.pdo'
            => 'PDO handle derived from the DBAL connection',

        // Settings and webhook queue of the Meta channels (fixed queries).
        'Xplaya\Core\Infrastructure\Persistence\PdoChannelGateway'
            => 'Meta channels gateway',

        // Conversations of the Meta channels and their messages (fixed queries).
        'Xplaya\Core\Infrastructure\Persistence\PdoConversationGateway'
            => 'Meta channels conversation gateway',

        // Metadata of uploaded files (one small table, fixed queries).
        'Xplaya\Core\Infrastructure\Persistence\PdoFileGateway'
            => 'file metadata gateway',

        // Reads the permission engine's own three tables (role_permission,
        // role_permission_field, entity_team) with fixed queries.
        'Xplaya\Core\Infrastructure\Persistence\PdoPermissionGateway'
            => 'permission engine gateway',

        // The SQL half of DataAccess: every business read and write. It is
        // the reason this list exists - and the reason it must stay short.
        'Xplaya\Core\Infrastructure\Persistence\DbalEntityGateway'
            => 'DataAccess persistence boundary',

        // Resolves a bearer token BEFORE a UserContext exists, so it
        // cannot go through DataAccess - one of the few things
        // genuinely allowed at the persistence boundary.
        'Xplaya\Core\Infrastructure\Persistence\ServiceCredentialGateway'
            => 'service-credential lookup and provisioning',

        // Reads/writes entity_definition and field_definition and runs
        // the DDL that brings a table in line with them - the schema
        // catalog is bootstrapping data DataAccess itself depends on to
        // know what a table looks like, so it cannot go through
        // DataAccess either.
        'Xplaya\Core\Infrastructure\Persistence\SchemaGateway'
            => 'schema catalog reads/writes and DDL execution',

        // Reads/writes xplaya_entity_formula - the per-entity computed-field
        // scripts. Same bootstrapping cycle as SchemaGateway just
        // above: CompositeEntityMetaProvider needs this to build EntityMeta,
        // and EntityMeta is what DataAccess itself depends on to know what
        // an entity looks like - it cannot go through DataAccess either.
        'Xplaya\Core\Infrastructure\Persistence\EntityFormulaGateway'
            => 'entity-level computed-field script catalog reads/writes',

        // Insert-only audit log for viewing/anonymizing personal data.
        // Its own table, never a business table, and it
        // cannot go through DataAccess either - the whole point of this
        // log is to record an action DataAccess's own ACL is deliberately
        // bypassed for (Access\DataPrivacy).
        'Xplaya\Core\Infrastructure\Persistence\DataPrivacyLogGateway'
            => 'audit log for viewing/anonymizing personal data',

        // The human half of xplaya_user - login lookups and
        // password provisioning. Its own gateway, kept separate from
        // ServiceCredentialGateway on purpose (see HumanUserGatewayInterface).
        'Xplaya\Core\Infrastructure\Persistence\HumanUserGateway'
            => 'human login lookup and password provisioning',

        // Reads/writes xplaya_relation_definition - the administered
        // entity-relation catalog. Same bootstrapping cycle as
        // SchemaGateway/EntityFormulaGateway above: CompositeEntityMetaProvider
        // needs this to build EntityMeta::$relations, and EntityMeta is what
        // DataAccess itself depends on - it cannot go through DataAccess either.
        'Xplaya\Core\Infrastructure\Persistence\RelationGateway'
            => 'entity-relation catalog reads/writes',

        // Grants a Role automatic full access to a newly created entity -
        // reads xplaya_role, writes xplaya_role_permission,
        // both from SchemaSynchronizer::createEntity() itself, which
        // cannot go through DataAccess for the same bootstrapping reason
        // SchemaGateway/RelationGateway above cannot: the entity being
        // granted access does not have a working ACL yet, that is the
        // whole point of this gateway.
        'Xplaya\Core\Infrastructure\Persistence\DefaultRolePermissionGateway'
            => 'default role-permission grants on entity creation',

        // Reads xplaya_label - resolved on every request, for any actor,
        // regardless of whether they can read the Label entity itself
        // through the ACL - same bootstrapping shape as
        // PdoPermissionGateway above, just for display text instead of
        // access rules.
        'Xplaya\Core\Infrastructure\Persistence\PdoLabelGateway'
            => 'label/i18n catalogue reads',

        // Reads/writes xplaya_menu_item - the navigation menu,
        // resolved on every request for any actor to build the sidebar,
        // and written to by SchemaSynchronizer::createEntity() itself
        // (same bootstrapping shape as DefaultRolePermissionGateway
        // above: a brand-new entity's menu item cannot go through
        // DataAccess, that entity has no working ACL yet).
        'Xplaya\Core\Infrastructure\Persistence\PdoMenuGateway'
            => 'navigation menu reads/writes',

        // Reads/writes xplaya_role (read-only), xplaya_role_permission,
        // xplaya_role_permission_field and xplaya_role_permission_global -
        // the /admin/permissions screens. None of the three
        // write tables have an EntityDefinition behind them (they are the
        // permission engine's own configuration, not business data), so
        // nothing else can write them - same reasoning as
        // SchemaGateway/RelationGateway/DefaultRolePermissionGateway
        // above. xplaya_role itself DOES have a working EntityDefinition
        // (Role, generic CRUD), but is read here anyway and
        // never through DataAccess: gating who may administer every
        // role's permissions by the ACTOR'S OWN role's ACL on the Role
        // entity would make it possible to lock every administrator out
        // of the one screen that could fix that exact misconfiguration -
        // #[IsGranted('ROLE_ADMIN')] on the controllers is the only gate.
        'Xplaya\Core\Infrastructure\Persistence\RolePermissionAdminGateway'
            => 'role-permission administration screens - matrix, field exceptions, global permissions',

        // Reads/writes xplaya_entity_layout - the administered detail/form
        // layout tree. Same bootstrapping cycle as SchemaGateway/
        // EntityFormulaGateway/RelationGateway above: CompositeEntityMetaProvider
        // needs this to build EntityMeta::$detailLayout, and EntityMeta is what
        // DataAccess itself depends on to know what an entity looks like - it
        // cannot go through DataAccess either.
        'Xplaya\Core\Infrastructure\Persistence\PdoLayoutGateway'
            => 'detail/form layout catalog reads/writes',

        // Reads/writes xplaya_entity_list_layout - qué columnas muestra la
        // vista lista de una entidad, y en qué orden (B040). Misma tabla
        // de bootstrapping que PdoLayoutGateway justo arriba (mismo tipo
        // de dato, otra tabla): CompositeEntityMetaProvider necesita esto
        // para armar EntityMeta::$layout->listFields, y EntityMeta es lo
        // que DataAccess necesita para saber cómo es una entidad - no
        // puede pasar por DataAccess tampoco.
        'Xplaya\Core\Infrastructure\Persistence\PdoListLayoutGateway'
            => 'list-view column catalog reads/writes',

        // Reads/writes xplaya_entity_search_layout - qué campos recorre el
        // cuadro de búsqueda de una entidad. Mismo motivo de bootstrapping
        // que PdoListLayoutGateway: alimenta EntityMeta, que DataAccess
        // necesita antes de poder existir.
        'Xplaya\Core\Infrastructure\Persistence\PdoSearchLayoutGateway'
            => 'search field catalog reads/writes',

        // Lee xplaya_record_activity, el historial de un registro. La
        // escritura no pasa por acá: va por el gateway de DataAccess, para
        // compartir transacción con el guardado.
        'Xplaya\Core\Infrastructure\Persistence\PdoActivityGateway'
            => 'record activity history reads',

        // Reads/writes xplaya_record_lock - the locked state of a record.
        // Nothing else may write that table.
        'Xplaya\Core\Infrastructure\Persistence\PdoRecordLockGateway'
            => 'record lock state reads/writes',

        // Reads/writes xplaya_field_sequence - the counters of the autonumber
        // fields. Nothing else may write that table: a number is taken in
        // one atomic statement.
        'Xplaya\Core\Infrastructure\Persistence\PdoFieldSequenceGateway'
            => 'autonumber counter reads/writes',

        // Reads/writes xplaya_entity_small_list_layout - qué columnas
        // muestra la tabla compacta de un hijo dentro de la vista de su
        // padre (B041). Misma tabla de bootstrapping que PdoListLayoutGateway
        // justo arriba (mismo tipo de dato, otra tabla, otra vista):
        // CompositeEntityMetaProvider necesita esto para armar
        // EntityMeta::$smallListFields, y EntityMeta es lo que DataAccess
        // necesita para saber cómo es una entidad - no puede pasar por
        // DataAccess tampoco.
        'Xplaya\Core\Infrastructure\Persistence\PdoSmallListLayoutGateway'
            => 'compact child-table column catalog reads/writes (parent view)',

        // Reads/writes xplaya_entity_small_detail_layout - el árbol
        // compacto del modal de crear/editar un hijo desde la vista de su
        // padre (B041). Misma justificación que PdoLayoutGateway/
        // PdoListLayoutGateway arriba: CompositeEntityMetaProvider necesita
        // esto para armar EntityMeta::$smallDetailLayout, y EntityMeta es lo
        // que DataAccess necesita para saber cómo es una entidad - no puede
        // pasar por DataAccess tampoco.
        'Xplaya\Core\Infrastructure\Persistence\PdoSmallDetailLayoutGateway'
            => 'compact create/edit-modal layout catalog reads/writes (parent view)',

        // Reads/writes xplaya_relation_button_layout - per (parent entity,
        // relation) exception to the show/hide "Nuevo"/"Seleccionar
        // registros relacionados" button default (B048). Same bootstrapping
        // reasoning as PdoSmallListLayoutGateway just above: Schema        // CompositeEntityMetaProvider needs this to populate
        // Access\Meta\RelationDefinition::$showCreateButton/$showAttachButton
        // on EntityMeta::$relations, and EntityMeta is what DataAccess itself
        // depends on to know what an entity looks like - it cannot go
        // through DataAccess either.
        'Xplaya\Core\Infrastructure\Persistence\PdoRelationButtonLayoutGateway'
            => 'per-relation button visibility exception reads/writes (parent view)',

        // Selection rules and the per-relation choice of which one applies;
        // read by SelectionRules, which DataAccess itself depends on.
        'Xplaya\Core\Infrastructure\Persistence\PdoSelectionRuleGateway'
            => 'selection rules (which records may be chosen when linking) reads/writes',

        // Reads/writes xplaya_field_enum_value - the catalog of allowed
        // values for an administered FieldType::Enum field (B007). Same
        // bootstrapping cycle as PdoLayoutGateway/EntityFormulaGateway/
        // RelationGateway above: Schema\DbEntityMetaProvider needs this to
        // populate FieldDefinition::$enumOptions, and EntityMeta is what
        // DataAccess itself depends on to know what an entity looks like -
        // it cannot go through DataAccess either.
        'Xplaya\Core\Infrastructure\Persistence\PdoFieldEnumValueGateway'
            => 'Enum field value-catalog reads/writes',

        // Reads/writes xplaya_system_setting - global system settings
        // (B036), a single-row table with no EntityDefinition behind it
        // (it is not an entity, has no ACL, does not appear in
        // /admin/schema) - same reasoning as RolePermissionAdminGateway
        // above: nothing else can write this table, and
        // #[IsGranted('ROLE_ADMIN')] on SystemSettingsPageController is
        // the only gate.
        'Xplaya\Core\Infrastructure\Persistence\PdoFieldDependencyGateway'
            => 'dependency rules between fields (catalog table)',
        'Xplaya\Core\Infrastructure\Persistence\PdoSystemSettingGateway'
            => 'global system-settings singleton row reads/writes',

        // Sets the session time zone of the shared handle at the start of
        // every request; it reads and writes no table.
        'Xplaya\Core\Infrastructure\Persistence\SessionTimeZone'
            => 'session time zone of the database handle',

        // Reads/writes xplaya_setup_plan_run - history of finished Setup IA
        // plans; small fixed-shape table, no row ACL, admin-only screens.
        'Xplaya\Core\Infrastructure\Persistence\PdoExecutedSetupPlanGateway'
            => 'Setup IA executed-plan history reads/writes',

        // Read/write xplaya_automation_rule and xplaya_automation_run - the
        // automation engine's rules and run log. Small fixed-shape tables, no
        // row ACL; they share the DBAL connection's PDO on purpose, so what
        // they write joins the transaction of the save that is running.
        'Xplaya\Core\Infrastructure\Persistence\PdoAutomationRuleGateway'
            => 'automation rules reads/writes',
        'Xplaya\Core\Infrastructure\Persistence\PdoAutomationRunGateway'
            => 'automation run log reads/writes',
        'Xplaya\Core\Infrastructure\Persistence\PdoPrintTemplateGateway'
            => 'print templates reads/writes',
        'Xplaya\Core\Infrastructure\Persistence\PdoConnectorGateway'
            => 'connectors to external systems and their operations reads/writes',
        'Xplaya\Core\Infrastructure\Persistence\PdoPullGateway'
            => 'timetable, cursor and history of the scheduled reads from external systems reads/writes',
        'Xplaya\Core\Infrastructure\Persistence\PdoPasswordResetGateway'
            => 'single-use password recovery links, read before there is any actor',
        'Xplaya\Core\Infrastructure\Persistence\PdoNotificationGateway'
            => 'notices to people and their e-mails: shares the connection of the save that queues a notice',
        'Xplaya\\Core\\Infrastructure\\Persistence\\PdoOutboundCallGateway'
            => 'outgoing call queue: shares the connection of the save that queues a call',
        'Xplaya\Core\Infrastructure\Persistence\PdoReportGateway'
            => 'report definitions reads/writes',
        'Xplaya\Core\Infrastructure\Persistence\PdoDashboardGateway'
            => 'dashboards, their roles and panels reads/writes',
        'Xplaya\Core\Infrastructure\Persistence\PdoReportPlacementGateway'
            => 'places where a report is shown outside a dashboard reads/writes',
        'Xplaya\Core\Infrastructure\Persistence\PdoHelpGateway'
            => 'contextual help reads/writes',
        'Xplaya\Core\Infrastructure\Persistence\PdoMigrationGateway'
            => 'schema migration control table and the execution of migration statements',
    ];

    /** Service ids that represent a database handle. */
    private const CONNECTION_IDS = [
        'doctrine.dbal.default_connection',
        'Doctrine\DBAL\Connection',
        'xplaya.pdo',
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (isset(self::ALLOWED[$id])) {
                continue;
            }

            if (!$this->isOurs($container, $id, $definition)) {
                continue;
            }

            $offending = $this->connectionReferencedBy($container, $definition);
            if ($offending === null) {
                continue;
            }

            throw new \LogicException(sprintf(
                'Service "%s" receives the database connection ("%s"), which is not allowed. '
                . 'Every read and write must go through DataAccess so that the permission engine '
                . 'cannot be bypassed. Inject DataAccessInterface instead. If this '
                . 'service genuinely belongs at the persistence boundary, add its service id to '
                . '%s::ALLOWED with a one-line justification.',
                $id,
                $offending,
                self::class,
            ));
        }
    }

    /**
     * Whether a definition is ours to police. Deliberately based on the
     * class namespace rather than on a list of framework prefixes to
     * exclude: an allowlist of what we own stays correct as dependencies
     * come and go, a denylist of theirs does not.
     */
    private function isOurs(ContainerBuilder $container, string $id, Definition $definition): bool
    {
        if (str_starts_with($id, 'xplaya.')) {
            return true;
        }

        $class = $definition->getClass();
        if ($class === null) {
            return false;
        }

        $class = (string) $container->getParameterBag()->resolveValue($class);

        return str_starts_with($class, 'Xplaya\\') || str_starts_with($class, 'App\\');
    }

    private function connectionReferencedBy(ContainerBuilder $container, Definition $definition): ?string
    {
        $candidates = [
            ...$definition->getArguments(),
            ...array_values($definition->getProperties()),
        ];

        foreach ($definition->getMethodCalls() as $call) {
            $candidates = [...$candidates, ...($call[1] ?? [])];
        }

        // A factory can be [new Reference('...'), 'method'] too.
        $factory = $definition->getFactory();
        if (is_array($factory)) {
            $candidates = [...$candidates, ...$factory];
        }

        return $this->findConnectionReference($container, $candidates);
    }

    /**
     * Walks nested arrays and wrapped arguments (service locators, tagged
     * iterators) as well as plain ones - otherwise the rule would be one
     * indirection away from meaningless.
     *
     * @param iterable<mixed> $values
     */
    private function findConnectionReference(ContainerBuilder $container, iterable $values): ?string
    {
        foreach ($values as $value) {
            if ($value instanceof Reference) {
                $id = (string) $value;
                if (in_array($this->canonicalId($container, $id), self::CONNECTION_IDS, true)) {
                    return $id;
                }
                continue;
            }

            if ($value instanceof ArgumentInterface) {
                $found = $this->findConnectionReference($container, $value->getValues());
                if ($found !== null) {
                    return $found;
                }
                continue;
            }

            if (is_array($value)) {
                $found = $this->findConnectionReference($container, $value);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /** Follows aliases so that Doctrine\DBAL\Connection and doctrine.dbal.default_connection are the same thing. */
    private function canonicalId(ContainerBuilder $container, string $id): string
    {
        $seen = [];

        while ($container->hasAlias($id) && !isset($seen[$id])) {
            $seen[$id] = true;
            $id = (string) $container->getAlias($id);
        }

        return $id;
    }
}
