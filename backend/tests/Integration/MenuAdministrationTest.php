<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\MenuGatewayInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Menu de navegacion administrable (docs/28) end to end, a traves del
 * contenedor real y una base real: PdoMenuGateway sobre xplaya_menu_item
 * (poblada por seed_demo.sql con la misma estructura que
 * _app_layout.html.twig tenia escrita a mano hasta docs/27), y el
 * auto-alta de item de menu que SchemaSynchronizer::createEntity() dispara
 * ahora (mismo espiritu que docs/22 con permisos y docs/23 con
 * name/detail).
 *
 * Fixture reload copiado de DataAccessTest::reloadFixtures() - ver esa
 * clase para el porque del regex de comentarios.
 */
final class MenuAdministrationTest extends KernelTestCase
{
    private Connection $connection;
    private MenuGatewayInterface $menu;
    private SchemaSynchronizer $synchronizer;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->menu = $container->get(MenuGatewayInterface::class);
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');

        $this->reloadFixtures();
    }

    private function reloadFixtures(): void
    {
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }

            $sql = preg_replace('/--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
    }

    public function test_the_seeded_menu_matches_the_navigation_structure_migrated_from_the_template(): void
    {
        $tree = $this->menu->findTree(includeHidden: false);

        self::assertSame(
            ['route', 'entity', 'entity', 'entity', 'group'],
            array_column($tree, 'kind'),
        );
        self::assertSame(
            ['Inicio', 'Cuentas', 'Contactos', 'Tareas', 'Administración'],
            array_column($tree, 'labelDefault'),
        );

        $admin = $tree[4];
        self::assertSame(
            ['Entidades', 'Roles', 'Etiquetas', 'Menú'],
            array_column($admin['children'], 'labelDefault'),
        );
    }

    public function test_hiding_an_item_removes_it_from_the_visible_tree_but_findById_still_sees_it(): void
    {
        $this->menu->setVisible('menu-task', false);

        $visibleLabels = array_column($this->menu->findTree(includeHidden: false), 'labelDefault');
        self::assertNotContains('Tareas', $visibleLabels);

        $stillThere = $this->menu->findById('menu-task');
        self::assertNotNull($stillThere);
        self::assertFalse($stillThere['visible']);

        $withHidden = array_column($this->menu->findTree(includeHidden: true), 'labelDefault');
        self::assertContains('Tareas', $withHidden);
    }

    public function test_reordering_the_top_level_does_not_touch_a_groups_own_children_order(): void
    {
        // Vuelta completa: Task pasa a ser el primero de nivel superior.
        $this->menu->reorder(null, ['menu-task', 'menu-inicio', 'menu-account', 'menu-contact', 'menu-admin']);

        $tree = $this->menu->findTree(includeHidden: true);
        self::assertSame(
            ['Tareas', 'Inicio', 'Cuentas', 'Contactos', 'Administración'],
            array_column($tree, 'labelDefault'),
        );

        // El grupo se movio de lugar pero sus hijos no se reordenaron -
        // reorder(null, ...) solo toco parent_id IS NULL.
        $admin = $tree[4];
        self::assertSame(
            ['Entidades', 'Roles', 'Etiquetas', 'Menú'],
            array_column($admin['children'], 'labelDefault'),
        );
    }

    public function test_reordering_a_groups_children_does_not_touch_the_top_level_order(): void
    {
        $this->menu->reorder('menu-admin', ['menu-admin-labels', 'menu-admin-menu', 'menu-admin-entities', 'menu-admin-roles']);

        $tree = $this->menu->findTree(includeHidden: true);
        self::assertSame(
            ['Inicio', 'Cuentas', 'Contactos', 'Tareas', 'Administración'],
            array_column($tree, 'labelDefault'),
        );

        $admin = $tree[4];
        self::assertSame(
            ['Etiquetas', 'Menú', 'Entidades', 'Roles'],
            array_column($admin['children'], 'labelDefault'),
        );
    }

    public function test_creating_an_entity_appends_a_visible_top_level_menu_item_for_it(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        $tree = $this->menu->findTree(includeHidden: false);
        $vendor = array_values(array_filter($tree, static fn (array $row): bool => $row['entityType'] === 'Vendor'));

        self::assertCount(1, $vendor);
        self::assertSame('entity', $vendor[0]['kind']);
        self::assertNull($vendor[0]['parentId']);
        self::assertTrue($vendor[0]['visible']);
        self::assertFalse($vendor[0]['requiresAdmin']);
        self::assertSame('Vendor.plural', $vendor[0]['labelKey']);
        self::assertSame('Vendors', $vendor[0]['labelDefault']);

        // Al final del nivel superior existente (Inicio/Cuentas/
        // Contactos/Tareas/Administración = sort_order 0..4), no
        // intercalado ni antes del grupo.
        self::assertSame(5, $vendor[0]['sortOrder']);
        self::assertSame('Vendor', end($tree)['entityType']);
    }
}
