<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Help;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Xplaya\Core\Access\Help\AdminHelpContexts;

final class AdminHelpContextsTest extends TestCase
{
    public function test_an_administration_route_is_named_after_its_screen(): void
    {
        self::assertSame('Admin.schema_field_new', AdminHelpContexts::forRoute('xplaya_admin_schema_field_new'));
        self::assertNull(AdminHelpContexts::forRoute('xplaya_admin_schema_field_delete'));
        self::assertNull(AdminHelpContexts::forRoute('xplaya_entity_list'));
    }

    public function test_every_step_of_the_administration_help_names_a_known_screen(): void
    {
        $entries = Yaml::parseFile(__DIR__ . '/../../../../../packages/xplaya-core/src/Resources/help/administracion.yaml');

        $unknown = [];
        foreach ($entries as $entry) {
            foreach ($entry['steps'] as $step) {
                if (!in_array($step['context'] ?? '', AdminHelpContexts::all(), true)) {
                    $unknown[] = $entry['key'] . ': ' . ($step['context'] ?? '(sin contexto)');
                }
            }
        }

        self::assertSame([], $unknown);
    }
}
