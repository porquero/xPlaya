<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * SchemaSynchronizer end to end, through the real container and a real
 * database (docs/10 §7): CREATE TABLE and ALTER TABLE really run, and are
 * verified back against information_schema exactly like the class itself
 * does - a test that only checked the entity_definition/field_definition
 * rows would miss a DDL statement that silently failed.
 *
 * Fixture reload copied from DataAccessTest::reloadFixtures() - see that
 * class for why the comment-stripping regex looks the way it does.
 */
final class SchemaSynchronizerTest extends KernelTestCase
{
    private Connection $connection;
    private SchemaSynchronizer $synchronizer;
    private EntityMetaProviderInterface $entities;
    private DataAccessInterface $dataAccess;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $this->entities = $container->get(EntityMetaProviderInterface::class);
        $this->dataAccess = $container->get(DataAccessInterface::class);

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

    public function test_creating_an_entity_produces_a_verified_ready_table(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: true, supportsTeamScope: false);

        $definition = $this->connection->fetchAssociative(
            'SELECT is_ready, supports_own_scope FROM xplaya_entity_definition WHERE name = ?',
            ['Vendor'],
        );
        self::assertNotFalse($definition);
        self::assertSame(1, (int) $definition['is_ready']);
        self::assertSame(1, (int) $definition['supports_own_scope']);

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertEqualsCanonicalizing(
            // 'name'/'detail' incluidos desde docs/23: createEntity() los
            // provisiona por defecto en toda entidad nueva, para que el
            // listado tenga algo que mostrar de entrada (ver ese doc).
            ['id', 'created_at', 'modified_at', 'created_by_id', 'modified_by_id', 'assigned_user_id', 'deleted', 'name', 'detail'],
            $columns,
        );

        // The catalog row database/schema.sql §1 was seeded for exactly this.
        $catalog = $this->connection->fetchAssociative('SELECT is_custom FROM xplaya_entity_type WHERE name = ?', ['Vendor']);
        self::assertNotFalse($catalog);
        self::assertSame(1, (int) $catalog['is_custom']);

        self::assertTrue($this->entities->has('Vendor'));
    }

    /**
     * docs/23: before this, a freshly created entity had zero business
     * fields, so Layout::listFields (DbEntityMetaProvider::toMeta() builds
     * it from field_definition) was empty and the list view showed
     * nothing but the "Editar" action - the exact bug Cristian hit.
     */
    public function test_creating_an_entity_provisions_default_name_and_detail_fields(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        $meta = $this->entities->get('Vendor');

        $name = $meta->fieldByLogicalName('name');
        self::assertNotNull($name);
        self::assertSame(FieldType::String, $name->type);
        self::assertTrue($name->nullable);

        $detail = $meta->fieldByLogicalName('detail');
        self::assertNotNull($detail);
        self::assertSame(FieldType::Text, $detail->type);
        self::assertTrue($detail->nullable);

        // DbEntityMetaProvider deriva el layout de los campos de negocio
        // sin que este test (ni createEntity()) toquen Layout para nada -
        // ver el comentario en SchemaSynchronizer::createEntity().
        self::assertContains('name', $meta->layout->listFields);
        self::assertContains('name', $meta->layout->detailFields);
        self::assertContains('detail', $meta->layout->detailFields);

        $vendorId = $this->dataAccess->create('Vendor', ['name' => 'Proveedor Uno'], new UserContext('user-camila', ['role-admin'], [], UserType::Regular));
        $result = $this->dataAccess->list('Vendor', new QueryCriteria(), new UserContext('user-camila', ['role-admin'], [], UserType::Regular));

        self::assertSame(1, $result->total);
        self::assertSame('Proveedor Uno', $result->rows[0]['name']);
        self::assertNotSame('', $vendorId);
    }

    public function test_an_entity_without_own_scope_gets_no_assigned_user_id_column(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertNotContains('assigned_user_id', $columns);
        self::assertFalse($this->entities->get('Vendor')->supportsOwnScope);
    }

    public function test_creating_the_same_entity_name_twice_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        $this->expectException(\LogicException::class);
        $this->synchronizer->createEntity('Vendor', 'vendor_two', supportsOwnScope: false, supportsTeamScope: false);
    }

    public function test_adding_a_nullable_field_is_instant_and_verified(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        $column = $this->connection->fetchAssociative(
            "SELECT IS_NULLABLE, COLUMN_TYPE FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'tax_id'",
        );
        self::assertNotFalse($column);
        self::assertSame('YES', $column['IS_NULLABLE']);

        $field = $this->connection->fetchAssociative('SELECT is_ready FROM xplaya_field_definition WHERE column_name = ?', ['tax_id']);
        self::assertSame(1, (int) $field['is_ready']);

        self::assertNotNull($this->entities->get('Vendor')->fieldByLogicalName('taxId'));
    }

    public function test_a_not_null_field_without_a_default_is_rejected_before_touching_the_database(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        try {
            $this->synchronizer->addField('Vendor', 'active', 'active', FieldType::Bool, nullable: false);
            self::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertNotContains('active', $columns, 'the rejected field must never reach the database');
    }

    public function test_a_not_null_field_with_an_explicit_default_is_instant_and_applies_to_new_rows(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->addField('Vendor', 'active', 'active', FieldType::Bool, nullable: false, defaultValue: '1');

        $this->connection->executeStatement(
            "INSERT INTO xplaya_vendor (id, created_at, modified_at, deleted) VALUES ('vend-1', NOW(), NOW(), 0)",
        );
        $active = $this->connection->fetchOne('SELECT active FROM xplaya_vendor WHERE id = ?', ['vend-1']);
        self::assertSame(1, (int) $active, 'MariaDB fills the explicit default on the row inserted above (docs/10 §2)');
    }

    public function test_id_and_enum_field_types_are_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        foreach ([FieldType::Id, FieldType::Enum] as $unsupported) {
            try {
                $this->synchronizer->addField('Vendor', 'x' . $unsupported->value, 'x_' . $unsupported->value, $unsupported, nullable: true);
                self::fail(sprintf('expected FieldType::%s to be rejected', $unsupported->name));
            } catch (\InvalidArgumentException) {
                // expected
            }
        }
    }

    public function test_adding_a_field_to_an_unknown_entity_is_rejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->synchronizer->addField('NotAnEntity', 'x', 'x', FieldType::String, nullable: true);
    }

    public function test_the_same_field_cannot_be_added_twice(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        $this->expectException(\LogicException::class);
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id_2', FieldType::String, nullable: true);
    }

    /**
     * The point of the whole chain (docs/10 §7): once created, a DB-defined
     * entity is not a special case anywhere else - DataAccess reads and
     * writes it through the same permission engine as Account or Task,
     * because both now arrive through the same EntityMetaProviderInterface
     * (CompositeEntityMetaProvider).
     */
    public function test_a_created_entity_is_fully_usable_through_the_real_permission_engine(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        // No manual INSERT into xplaya_role_permission here anymore
        // (docs/22): role-admin carries grants_full_entity_access=1 in
        // seed_demo.sql, so createEntity() above already granted it
        // create/read/edit/delete='all' on Vendor by itself - this is
        // exactly the gap that used to make a freshly created entity
        // ("pqr", in production) unusable until someone ran that INSERT
        // by hand.
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $id = $this->dataAccess->create('Vendor', ['taxId' => '76.123.456-7'], $camila);
        $vendor = $this->dataAccess->find('Vendor', $id, $camila);

        self::assertNotNull($vendor);
        self::assertSame('76.123.456-7', $vendor['taxId']);

        $result = $this->dataAccess->list('Vendor', new QueryCriteria(), $camila);
        self::assertSame(1, $result->total);
    }

    /**
     * The mechanism behind the test above, isolated: createEntity() must
     * write exactly one xplaya_role_permission row per action for every
     * role flagged grants_full_entity_access (only role-admin in
     * seed_demo.sql), all at access_level='all', and NOTHING for a role
     * that is not flagged - Sales Representative does not suddenly gain
     * access to an entity it was never granted (docs/22).
     */
    public function test_creating_an_entity_grants_full_access_only_to_flagged_roles(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        $adminGrants = $this->connection->fetchAllAssociative(
            'SELECT action, access_level FROM xplaya_role_permission WHERE role_id = ? AND entity_type = ? ORDER BY action',
            ['role-admin', 'Vendor'],
        );

        self::assertSame(
            // ORDER BY sobre una columna ENUM ordena por la posicion
            // declarada en el ENUM (database/schema.sql:
            // ENUM('create','read','edit','delete')), no alfabeticamente -
            // comportamiento de MySQL/MariaDB, no un capricho de este test.
            [
                ['action' => 'create', 'access_level' => 'all'],
                ['action' => 'read', 'access_level' => 'all'],
                ['action' => 'edit', 'access_level' => 'all'],
                ['action' => 'delete', 'access_level' => 'all'],
            ],
            $adminGrants,
        );

        $salesRepGrants = $this->connection->fetchAllAssociative(
            'SELECT action FROM xplaya_role_permission WHERE role_id = ? AND entity_type = ?',
            ['role-sales-rep', 'Vendor'],
        );

        self::assertSame([], $salesRepGrants);
    }

    /**
     * docs/25: reproduce el caso real que reportó Cristian - una relación
     * HasMany sin junction (Hijo BelongsTo Padre via "papaId"/papa_id) - y
     * confirmar que searchLabel() con excludeRelatedToType/Id (lo que llama
     * el picker de "Seleccionar registros relacionados") deja afuera los
     * Hijo que ya apuntan al Padre consultado, sin tocar los demás.
     */
    public function test_search_label_excludes_records_already_pointing_at_the_given_relation_source(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->createEntity('Hijo', 'hijo', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->createRelation('Hijo', 'Padre', 'papa', 'hijos', 'papa_id');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $padre1 = $this->dataAccess->create('Padre', ['name' => 'Padre Uno'], $camila);
        $padre2 = $this->dataAccess->create('Padre', ['name' => 'Padre Dos'], $camila);

        $hijoRelacionado1 = $this->dataAccess->create('Hijo', ['name' => 'Hijo Relacionado 1', 'papaId' => $padre1], $camila);
        $hijoRelacionado2 = $this->dataAccess->create('Hijo', ['name' => 'Hijo Relacionado 2', 'papaId' => $padre1], $camila);
        $hijoDeOtroPadre = $this->dataAccess->create('Hijo', ['name' => 'Hijo De Otro Padre', 'papaId' => $padre2], $camila);
        $hijoSinPadre = $this->dataAccess->create('Hijo', ['name' => 'Hijo Sin Padre'], $camila);

        $result = $this->dataAccess->searchLabel('Hijo', '', $camila, 20, 'Padre', $padre1);
        $ids = array_map(static fn (array $row): string => $row['id'], $result->rows);

        self::assertNotContains($hijoRelacionado1, $ids, 'ya apunta a padre1 - no debe reofrecerse en el picker');
        self::assertNotContains($hijoRelacionado2, $ids, 'ya apunta a padre1 - no debe reofrecerse en el picker');
        self::assertContains($hijoDeOtroPadre, $ids, 'apunta a otro padre - sigue siendo una opción válida');
        self::assertContains($hijoSinPadre, $ids, 'sin padre asignado - sigue siendo una opción válida');
    }

    /**
     * Una relación inexistente entre las dos entidades (docs/25) no debe
     * tumbar la búsqueda - se degrada a un resultado sin filtrar, igual que
     * ya hace sin campo etiqueta legible o sin término todavía.
     */
    public function test_search_label_degrades_gracefully_when_the_exclude_relation_does_not_exist(): void
    {
        $this->synchronizer->createEntity('Hijo', 'hijo', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->createEntity('Otro', 'otro', supportsOwnScope: false, supportsTeamScope: false);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $hijoId = $this->dataAccess->create('Hijo', ['name' => 'Hijo Cualquiera'], $camila);

        // 'Hijo' no tiene ninguna relación BelongsTo hacia 'Otro' - una
        // petición mal armada o desactualizada no debe tirar un 500, tiene
        // que comportarse como una búsqueda normal sin filtrar.
        $result = $this->dataAccess->searchLabel('Hijo', '', $camila, 20, 'Otro', 'cualquier-id');

        self::assertContains($hijoId, array_map(static fn (array $row): string => $row['id'], $result->rows));
    }

    /**
     * docs/26: el switch "Solo disponibles" (onlyUnassignedTo) es más
     * estricto que la exclusión de docs/25 - no sólo saca lo que ya
     * pertenece al Padre consultado, sino cualquier Hijo ya asignado a
     * OTRO Padre, para no reasignarlo sin querer desde el picker.
     */
    public function test_search_label_only_unassigned_excludes_records_already_pointing_at_any_source(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->createEntity('Hijo', 'hijo', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->createRelation('Hijo', 'Padre', 'papa', 'hijos', 'papa_id');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $padre1 = $this->dataAccess->create('Padre', ['name' => 'Padre Uno'], $camila);
        $padre2 = $this->dataAccess->create('Padre', ['name' => 'Padre Dos'], $camila);

        $hijoDePadre1 = $this->dataAccess->create('Hijo', ['name' => 'Hijo De Padre Uno', 'papaId' => $padre1], $camila);
        $hijoDePadre2 = $this->dataAccess->create('Hijo', ['name' => 'Hijo De Padre Dos', 'papaId' => $padre2], $camila);
        $hijoSinPadre = $this->dataAccess->create('Hijo', ['name' => 'Hijo Sin Padre'], $camila);

        $result = $this->dataAccess->searchLabel('Hijo', '', $camila, 20, 'Padre', $padre1, onlyUnassignedTo: true);
        $ids = array_map(static fn (array $row): string => $row['id'], $result->rows);

        self::assertNotContains($hijoDePadre1, $ids, 'ya es de Padre Uno');
        self::assertNotContains($hijoDePadre2, $ids, 'ya pertenece a Padre Dos - "Solo disponibles" también debe excluirlo');
        self::assertContains($hijoSinPadre, $ids, 'sin padre asignado - es la única opción válida');
    }
}
