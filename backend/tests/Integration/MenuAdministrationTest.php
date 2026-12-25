<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\MenuGatewayInterface;
use Xplaya\Core\Admin\MenuAdministrator;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Menu de navegacion administrable end to end, a traves del
 * contenedor real y una base real: PdoMenuGateway sobre xplaya_menu_item
 * (poblada por seed_demo.sql con la misma estructura que
 * _app_layout.html.twig tenia escrita a mano antes), y el
 * auto-alta de item de menu que SchemaSynchronizer::createEntity() dispara
 * ahora (mismo espiritu que el alta automatica de permisos y de
 * name/detail).
 *
 * Desde B010 tambien cubre MenuAdministrator: crear/editar/
 * borrar/mover items de menu - lo que antes quedaba como "SQL a mano".
 * Tambien cubre createLink() - el cuarto kind, 'link', para
 * una URL cualquiera que no corresponde a ninguna entidad ni ruta.
 *
 * Fixture reload copiado de DataAccessTest::reloadFixtures() - ver esa
 * clase para el porque del regex de comentarios.
 */
final class MenuAdministrationTest extends KernelTestCase
{
    private Connection $connection;
    private MenuGatewayInterface $menu;
    private SchemaSynchronizer $synchronizer;
    private MenuAdministrator $administrator;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->menu = $container->get(MenuGatewayInterface::class);
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $this->administrator = $container->get('test.xplaya.menu_administrator');

        $this->reloadFixtures();
    }

    private function reloadFixtures(): void
    {
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }

            foreach ((new \Xplaya\Core\Access\Migration\SqlStatementSplitter())->split($sql) as $statement) {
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
            ['Entidades', 'Roles', 'Etiquetas', 'Menú', 'Permisos', 'Configuración general', 'Setup IA', 'Reglas automáticas', 'Plantillas de impresión', 'Ayuda', 'Informes', 'Tableros', 'Actividad', 'Conectores', 'Canales'],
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
            ['Entidades', 'Roles', 'Etiquetas', 'Menú', 'Permisos', 'Configuración general', 'Setup IA', 'Reglas automáticas', 'Plantillas de impresión', 'Ayuda', 'Informes', 'Tableros', 'Actividad', 'Conectores', 'Canales'],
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
            ['Etiquetas', 'Menú', 'Entidades', 'Roles', 'Permisos', 'Configuración general', 'Setup IA', 'Reglas automáticas', 'Plantillas de impresión', 'Ayuda', 'Informes', 'Tableros', 'Actividad', 'Conectores', 'Canales'],
            array_column($admin['children'], 'labelDefault'),
        );
    }

    public function test_creating_an_entity_appends_a_visible_top_level_menu_item_for_it(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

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

    public function test_creating_a_group_appends_it_visible_at_the_end_of_the_top_level(): void
    {
        $this->administrator->createGroup('Reportes', 'report', requiresAdmin: true);

        $tree = $this->menu->findTree(includeHidden: false);
        $group = end($tree);

        self::assertSame('group', $group['kind']);
        self::assertSame('Reportes', $group['labelDefault']);
        self::assertSame('report', $group['icon']);
        self::assertTrue($group['requiresAdmin']);
        self::assertTrue($group['visible']);
        self::assertNull($group['parentId']);
        self::assertSame(5, $group['sortOrder']);
        self::assertSame([], $group['children']);
    }

    public function test_creating_a_group_rejects_an_empty_label(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->createGroup('   ', 'report', requiresAdmin: false);
    }

    public function test_creating_a_group_rejects_an_empty_icon(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->createGroup('Reportes', '  ', requiresAdmin: false);
    }

    public function test_updating_an_item_changes_label_icon_and_requires_admin_without_touching_its_identity(): void
    {
        $this->administrator->updateItem('menu-task', 'Mis tareas', 'checkbox-filled', requiresAdmin: true);

        $updated = $this->menu->findById('menu-task');
        self::assertSame('Mis tareas', $updated['labelDefault']);
        self::assertSame('checkbox-filled', $updated['icon']);
        self::assertTrue($updated['requiresAdmin']);

        // Identidad intacta - kind, entityType y labelKey no se tocan.
        self::assertSame('entity', $updated['kind']);
        self::assertSame('Task', $updated['entityType']);
        self::assertSame('Task.plural', $updated['labelKey']);
    }

    public function test_updating_rejects_an_empty_label(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->updateItem('menu-task', '   ', 'checkbox', requiresAdmin: false);
    }

    public function test_updating_an_unknown_item_is_rejected(): void
    {
        $this->expectException(\LogicException::class);

        $this->administrator->updateItem('does-not-exist', 'Etiqueta', 'icon', requiresAdmin: false);
    }

    public function test_deleting_an_item_marks_it_deleted_and_it_disappears_from_both_trees(): void
    {
        $this->administrator->delete('menu-task');

        self::assertNull($this->menu->findById('menu-task'));

        $visibleLabels = array_column($this->menu->findTree(includeHidden: false), 'labelDefault');
        $allLabels = array_column($this->menu->findTree(includeHidden: true), 'labelDefault');
        self::assertNotContains('Tareas', $visibleLabels);
        self::assertNotContains('Tareas', $allLabels);
    }

    public function test_deleting_a_group_with_children_is_rejected(): void
    {
        try {
            $this->administrator->delete('menu-admin');
            self::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // esperado
        }

        // No quedo a medio borrar - sigue ahí, con sus hijos intactos.
        $stillThere = $this->menu->findById('menu-admin');
        self::assertNotNull($stillThere);
    }

    public function test_deleting_an_emptied_group_succeeds(): void
    {
        $this->administrator->createGroup('Vacío', 'folder', requiresAdmin: false);
        $tree = $this->menu->findTree(includeHidden: true);
        $group = end($tree);

        $this->administrator->delete($group['id']);

        self::assertNull($this->menu->findById($group['id']));
    }

    public function test_moving_an_item_into_a_group_appends_it_at_the_end_of_its_children(): void
    {
        $this->administrator->moveToGroup('menu-task', 'menu-admin');

        $moved = $this->menu->findById('menu-task');
        self::assertSame('menu-admin', $moved['parentId']);
        self::assertSame(15, $moved['sortOrder']);

        $tree = $this->menu->findTree(includeHidden: true);
        $admin = array_values(array_filter($tree, static fn (array $row): bool => $row['id'] === 'menu-admin'))[0];
        self::assertSame(
            ['Entidades', 'Roles', 'Etiquetas', 'Menú', 'Permisos', 'Configuración general', 'Setup IA', 'Reglas automáticas', 'Plantillas de impresión', 'Ayuda', 'Informes', 'Tableros', 'Actividad', 'Conectores', 'Canales', 'Tareas'],
            array_column($admin['children'], 'labelDefault'),
        );

        // Ya no aparece en el nivel superior.
        self::assertNotContains('Tareas', array_column($tree, 'labelDefault'));
    }

    public function test_moving_an_item_back_to_the_top_level_appends_it_at_the_end(): void
    {
        $this->administrator->moveToGroup('menu-admin-labels', null);

        $moved = $this->menu->findById('menu-admin-labels');
        self::assertNull($moved['parentId']);
        self::assertSame(5, $moved['sortOrder']);

        $tree = $this->menu->findTree(includeHidden: true);
        self::assertSame('Etiquetas', end($tree)['labelDefault']);
    }

    public function test_moving_a_group_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->moveToGroup('menu-admin', null);
    }

    public function test_moving_into_an_unknown_target_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->moveToGroup('menu-task', 'does-not-exist');
    }

    public function test_moving_into_a_non_group_target_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->moveToGroup('menu-task', 'menu-account');
    }

    public function test_creating_a_link_appends_it_visible_at_the_end_of_the_top_level(): void
    {
        $this->administrator->createLink('Panel externo', 'link', requiresAdmin: true, url: 'https://panel.example.com');

        $tree = $this->menu->findTree(includeHidden: false);
        $link = end($tree);

        self::assertSame('link', $link['kind']);
        self::assertSame('Panel externo', $link['labelDefault']);
        self::assertSame('link', $link['icon']);
        self::assertTrue($link['requiresAdmin']);
        self::assertTrue($link['visible']);
        self::assertNull($link['parentId']);
        self::assertSame('https://panel.example.com', $link['url']);
        self::assertSame(5, $link['sortOrder']);
        self::assertNull($link['entityType']);
        self::assertNull($link['routeName']);
    }

    public function test_creating_a_link_accepts_an_internal_path(): void
    {
        $this->administrator->createLink('Ayuda', 'help', requiresAdmin: false, url: '/ayuda/faq');

        $link = end($this->menu->findTree(includeHidden: true));
        self::assertSame('/ayuda/faq', $link['url']);
    }

    public function test_creating_a_link_rejects_an_empty_url(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->createLink('Panel', 'link', requiresAdmin: false, url: '   ');
    }

    public function test_creating_a_link_rejects_a_url_that_is_neither_internal_nor_absolute(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->createLink('Panel', 'link', requiresAdmin: false, url: 'javascript:alert(1)');
    }

    public function test_updating_a_links_url_changes_it(): void
    {
        $this->administrator->createLink('Panel', 'link', requiresAdmin: false, url: 'https://old.example.com');
        $link = end($this->menu->findTree(includeHidden: true));

        $this->administrator->updateItem($link['id'], 'Panel nuevo', 'link-filled', requiresAdmin: true, url: 'https://new.example.com');

        $updated = $this->menu->findById($link['id']);
        self::assertSame('Panel nuevo', $updated['labelDefault']);
        self::assertSame('link-filled', $updated['icon']);
        self::assertTrue($updated['requiresAdmin']);
        self::assertSame('https://new.example.com', $updated['url']);
        self::assertSame('link', $updated['kind']);
    }

    public function test_updating_a_non_link_item_ignores_a_url_argument(): void
    {
        // Aunque alguien pase $url, MenuAdministrator lo descarta para
        // cualquier kind que no sea 'link' - la columna sigue en null.
        $this->administrator->updateItem('menu-task', 'Mis tareas', 'checkbox', requiresAdmin: false, url: 'https://example.com');

        $updated = $this->menu->findById('menu-task');
        self::assertNull($updated['url']);
    }
}
