<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Help;

/**
 * The help contexts of the administration screens. A screen is named after its
 * route ("xplaya_admin_schema_field_new" is "Admin.schema_field_new"), so a help
 * step can say where it applies without any screen declaring it. Only screens
 * a person lands on (GET) are listed; an action that redirects has no help.
 */
final class AdminHelpContexts
{
    private const PREFIX = 'xplaya_admin_';

    private const SCREENS = [
        'activity',
        'automations', 'automation_new', 'automation_edit', 'automation_diagram', 'automation_runs',
        'dashboards', 'dashboard_new', 'dashboard_edit',
        'help', 'help_new', 'help_edit',
        'menu_list', 'menu_item_edit',
        'permissions_list', 'permissions_role', 'permissions_role_fields',
        'print_templates', 'print_template_new', 'print_template_edit', 'print_template_preview',
        'reports', 'report_new', 'report_edit',
        'schema_list', 'schema_entity_new', 'schema_entity_detail', 'schema_entity_options',
        'schema_entity_formula', 'schema_entity_dependencies',
        'schema_entity_layout_detail', 'schema_entity_layout_list', 'schema_entity_layout_small_list',
        'schema_entity_layout_small_detail', 'schema_entity_layout_relations', 'schema_entity_layout_search',
        'schema_entity_selection_rules', 'schema_entity_selection_relations',
        'schema_field_new', 'schema_field_edit', 'schema_field_enum_values', 'schema_field_type_change',
        'schema_relation_new', 'schema_type_change_job',
        'settings', 'setup_ia', 'channels', 'channel_leads', 'channel_agent', 'channel_privacy',
    ];

    /** The context of a route, or null when the route is not a listed administration screen. */
    public static function forRoute(string $route): ?string
    {
        if (!str_starts_with($route, self::PREFIX)) {
            return null;
        }
        $screen = substr($route, strlen(self::PREFIX));

        return in_array($screen, self::SCREENS, true) ? 'Admin.' . $screen : null;
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_map(static fn (string $screen): string => 'Admin.' . $screen, self::SCREENS);
    }
}
