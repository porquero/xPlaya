<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Exception\FormulaException;
use Xplaya\Core\Access\Exception\RequiredFieldMissingException;
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\LinkTemplate;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * SchemaSynchronizer end to end, through the real container and a real
 * database: CREATE TABLE and ALTER TABLE really run, and are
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
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $definition = $this->connection->fetchAssociative(
            'SELECT is_ready, supports_own_scope, supports_team_scope FROM xplaya_entity_definition WHERE name = ?',
            ['Vendor'],
        );
        self::assertNotFalse($definition);
        self::assertSame(1, (int) $definition['is_ready']);
        self::assertSame(1, (int) $definition['supports_own_scope']);
        self::assertSame(1, (int) $definition['supports_team_scope']);

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertEqualsCanonicalizing(
            // 'name'/'detail' incluidos porque createEntity() los
            // provisiona por defecto en toda entidad nueva, para que el
            // listado tenga algo que mostrar de entrada.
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
     * Before this, a freshly created entity had zero business
     * fields, so Layout::listFields (DbEntityMetaProvider::toMeta() builds
     * it from field_definition) was empty and the list view showed
     * nothing but the "Editar" action - the exact bug Cristian hit.
     */
    public function test_creating_an_entity_provisions_default_name_and_detail_fields(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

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

    /**
     * 'name'/'detail' los agrega createEntity() sin que ningún formulario
     * los pida (a diferencia de un campo agregado con addField(), que sí
     * tiene su propio "Nombre"/"Nombre en plural") - sin esto, ninguno de
     * los dos tenía fila en xplaya_label al crear la entidad, y el
     * fallback humanize() los mostraba en inglés ('Name'/'Detail') hasta
     * que alguien creara la fila a mano. Siempre se siembran, sin
     * depender de si se pasó "Nombre"/"Nombre en plural" para la entidad
     * misma.
     */
    public function test_creating_an_entity_seeds_default_labels_for_name_and_detail(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $nameLabel = $this->connection->fetchAssociative(
            "SELECT label FROM xplaya_label WHERE label_key = 'Vendor.name' AND locale = 'es_ES'",
        );
        self::assertNotFalse($nameLabel);
        self::assertSame('Nombre', $nameLabel['label']);

        $detailLabel = $this->connection->fetchAssociative(
            "SELECT label FROM xplaya_label WHERE label_key = 'Vendor.detail' AND locale = 'es_ES'",
        );
        self::assertNotFalse($detailLabel);
        self::assertSame('Detalle', $detailLabel['label']);
    }

    /**
     * Mismo `upsert()` de siempre: una fila cargada a mano para
     * 'Vendor.name' antes de crear la entidad (por ejemplo, un
     * administrador anticipándose desde entities/Label) se actualiza al
     * texto por defecto, nunca se duplica - igual que ya se probaba para
     * el labelKey base de la entidad.
     */
    public function test_creating_an_entity_updates_a_preexisting_name_label_instead_of_duplicating_it(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_label (id, label_key, locale, label, created_at, modified_at, deleted)
             VALUES ('lbl-1', 'Vendor.name', 'es_ES', 'Provisorio', NOW(), NOW(), 0)",
        );

        $this->synchronizer->createEntity('Vendor', 'vendor');

        $rows = $this->connection->fetchAllAssociative(
            "SELECT label FROM xplaya_label WHERE label_key = 'Vendor.name' AND locale = 'es_ES'",
        );
        self::assertCount(1, $rows);
        self::assertSame('Nombre', $rows[0]['label']);
    }

    /**
     * supportsOwnScope/supportsTeamScope tienen default `true` en
     * createEntity() (revisado tras la primera versión de esto, que los
     * forzaba sin excepción): quien no pasa nada obtiene la franja fija
     * de auditoría de entrada, sin tener que pensarlo - el caso común es
     * una entidad de negocio.
     */
    public function test_creating_an_entity_defaults_to_own_and_team_scope(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertContains('assigned_user_id', $columns);

        $meta = $this->entities->get('Vendor');
        self::assertTrue($meta->supportsOwnScope);
        self::assertTrue($meta->supportsTeamScope);
    }

    /**
     * El opt-out explícito sigue andando - para una entidad auxiliar/
     * técnica que de verdad no necesita dueño ni equipo (el checkbox
     * destildado en el formulario, o `--no-own-scope`/`--no-team-scope`
     * en el comando de consola llegan acá igual, como `false` explícito).
     */
    public function test_creating_an_entity_can_opt_out_of_own_and_team_scope(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertNotContains('assigned_user_id', $columns);

        $meta = $this->entities->get('Vendor');
        self::assertFalse($meta->supportsOwnScope);
        self::assertFalse($meta->supportsTeamScope);
    }

    /**
     * (B039) editableByDefault nace en false salvo que se pida
     * explícitamente - mismo criterio "opt-in, no la regla" que
     * EntityDefinition::editableByDefault() ya documenta para el lado de
     * código (LabelDefinition es el único override, ver su test unitario
     * homólogo en CompositeEntityMetaProviderTest si existiera - acá
     * cubrimos el lado Entity Manager).
     */
    public function test_creating_an_entity_defaults_to_not_editable_by_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $meta = $this->entities->get('Vendor');
        self::assertFalse($meta->editableByDefault);
        self::assertFalse($this->synchronizer->isEditableByDefault('Vendor'));
    }

    /**
     * El opt-in explícito al crear (el checkbox de entity_new.html.twig,
     * o --editable-by-default en xplaya:schema:create-entity) llega acá
     * igual que ownScope/teamScope - y termina en el EntityMeta real que
     * EntityListPageController lee, no solo en la fila de
     * entity_definition.
     */
    public function test_creating_an_entity_can_opt_into_editable_by_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', editableByDefault: true);

        $meta = $this->entities->get('Vendor');
        self::assertTrue($meta->editableByDefault);
        self::assertTrue($this->synchronizer->isEditableByDefault('Vendor'));
    }

    /**
     * setEditableByDefault(), a diferencia de setCustomizable(), SÍ
     * invalida el catálogo de EntityMeta - editableByDefault viaja hasta
     * EntityMeta (EntityListPageController lo necesita fresco en cada
     * render de la vista lista), mientras que is_customizable nunca salió
     * de la fila de entity_definition. Este test confirma que
     * $this->entities->get() ve el cambio sin un request nuevo de por
     * medio.
     */
    public function test_toggling_editable_by_default_is_reflected_immediately_in_entity_meta(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        self::assertFalse($this->entities->get('Vendor')->editableByDefault);

        $this->synchronizer->setEditableByDefault('Vendor', true);
        self::assertTrue($this->entities->get('Vendor')->editableByDefault);
        self::assertTrue($this->synchronizer->isEditableByDefault('Vendor'));

        $this->synchronizer->setEditableByDefault('Vendor', false);
        self::assertFalse($this->entities->get('Vendor')->editableByDefault);
        self::assertFalse($this->synchronizer->isEditableByDefault('Vendor'));
    }

    private function vendorHasAssignedUserColumn(): bool
    {
        return in_array('assigned_user_id', $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        ), true);
    }

    /** El alcance se cambia después de creada la entidad, y se refleja de inmediato. */
    public function test_scope_can_be_turned_off_and_on_again_keeping_the_column(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->synchronizer->setScope('Vendor', false, false);
        self::assertFalse($this->entities->get('Vendor')->supportsOwnScope);
        self::assertFalse($this->entities->get('Vendor')->supportsTeamScope);
        self::assertTrue($this->vendorHasAssignedUserColumn(), 'apagar el alcance conserva la columna y sus datos');

        $this->synchronizer->setScope('Vendor', true, true);
        self::assertTrue($this->entities->get('Vendor')->supportsOwnScope);
        self::assertTrue($this->entities->get('Vendor')->supportsTeamScope);
    }

    public function test_turning_own_scope_on_adds_the_assigned_user_column_when_the_table_lacks_it(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', false, false);
        self::assertFalse($this->vendorHasAssignedUserColumn());

        $this->synchronizer->setScope('Vendor', true, false);

        self::assertTrue($this->vendorHasAssignedUserColumn());
        self::assertTrue($this->entities->get('Vendor')->supportsOwnScope);
        self::assertFalse($this->entities->get('Vendor')->supportsTeamScope);
    }

    /** Una entidad de sistema acepta excepciones a lo que dice su clase, y volver al valor de la clase las borra. */
    public function test_a_system_entity_keeps_exceptions_to_what_its_class_says(): void
    {
        $code = $this->entities->get('Role');
        self::assertFalse($code->editableByDefault);
        self::assertTrue($code->recordsHistory);

        $this->synchronizer->setSystemEntityOptions('Role', true, true, false);
        self::assertTrue($this->entities->get('Role')->editableByDefault);
        self::assertFalse($this->entities->get('Role')->recordsHistory);

        $this->synchronizer->setSystemEntityOptions('Role', true, false, true);
        self::assertFalse($this->entities->get('Role')->editableByDefault);
        self::assertTrue($this->entities->get('Role')->recordsHistory);
        self::assertSame(
            [null, null],
            array_values($this->connection->fetchNumeric("SELECT edit_by_default_override, records_history_override FROM xplaya_entity_definition WHERE name = 'Role'")),
            'igualar a la clase no deja excepciones guardadas',
        );
    }

    public function test_system_entity_options_reject_an_entity_that_is_not_defined_in_code(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->expectException(\LogicException::class);

        $this->synchronizer->setSystemEntityOptions('Vendor', true, false, true);
    }

    /** Una entidad de sistema sin alcance puede recibirlo: se agregan la columna, el campo y la relación. */
    public function test_a_system_entity_can_get_assigned_user_and_teams_added(): void
    {
        $before = $this->entities->get('Label');
        self::assertFalse($before->supportsOwnScope);
        self::assertFalse($before->supportsTeamScope);
        self::assertNull($before->fieldByLogicalName('assignedUserId'));
        self::assertNull($before->relation('teams'));

        $this->synchronizer->setScope('Label', true, true);

        $after = $this->entities->get('Label');
        self::assertTrue($after->supportsOwnScope);
        self::assertTrue($after->supportsTeamScope);
        self::assertNotNull($after->fieldByLogicalName('assignedUserId'));
        self::assertNotNull($after->relation('teams'));
        self::assertTrue(in_array('assigned_user_id', $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_label'",
        ), true));

        $this->synchronizer->setScope('Label', false, false);
        self::assertFalse($this->entities->get('Label')->supportsOwnScope);
        self::assertFalse($this->entities->get('Label')->supportsTeamScope);
    }

    /**
     * isEditableByDefault() es null para una entidad sin fila en
     * entity_definition - de código, nunca personalizada - mismo criterio
     * que isCustomizable() ya usa. 'Role' sigue siendo EntityRegistry de
     * punta a punta, así que nunca tuvo fila propia (Task ya la tiene: se
     * siembra abierta a personalización).
     */
    public function test_is_editable_by_default_is_null_for_a_pure_code_defined_entity(): void
    {
        self::assertNull($this->synchronizer->isEditableByDefault('Role'));
    }

    public function test_creating_the_same_entity_name_twice_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->createEntity('Vendor', 'vendor_two');
    }

    /**
     * "Nombre" en entity_new.html.twig - opcional, nuevo a pedido de
     * Cristian (verbatim en vivo: no sabía cómo nombrar el labelKey para
     * una entidad con espacio/tilde como "Esta sí"). Cuando llega, queda
     * en xplaya_label con el mismo labelKey que Http\Labels::entity() ya
     * resuelve - sin esto, un administrador tenía que crear esa fila a
     * mano desde entities/Label, adivinando la clave exacta.
     */
    public function test_creating_an_entity_seeds_the_base_label_when_given_one(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', label: 'Proveedor');

        $row = $this->connection->fetchAssociative(
            "SELECT label, deleted FROM xplaya_label WHERE label_key = 'Vendor' AND locale = 'es_ES'",
        );
        self::assertNotFalse($row);
        self::assertSame('Proveedor', $row['label']);
        self::assertSame(0, (int) $row['deleted']);
    }

    /**
     * "Nombre" sigue siendo opcional - createEntity() andaba sin esto
     * antes, y omitirlo no debe dejar ninguna fila huérfana en
     * xplaya_label (el fallback humanize($name) de Http\Labels sigue
     * resolviendo igual que siempre).
     */
    public function test_creating_an_entity_without_a_label_writes_nothing_to_the_label_table(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $row = $this->connection->fetchAssociative(
            "SELECT 1 FROM xplaya_label WHERE label_key = 'Vendor'",
        );
        self::assertFalse($row);
    }

    /**
     * "Nombre en plural" (B029, a pedido de Cristian: "estandariza ...
     * también label plural") - mismo mecanismo que el singular de arriba,
     * pero con el sufijo '.plural' que Http\Labels::entityPlural() ya
     * resuelve (con fallback a $entityType . 's' cuando no hay fila).
     */
    public function test_creating_an_entity_seeds_the_plural_label_when_given_one(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', labelPlural: 'Proveedores');

        $row = $this->connection->fetchAssociative(
            "SELECT label, deleted FROM xplaya_label WHERE label_key = 'Vendor.plural' AND locale = 'es_ES'",
        );
        self::assertNotFalse($row);
        self::assertSame('Proveedores', $row['label']);
        self::assertSame(0, (int) $row['deleted']);
    }

    /**
     * "Nombre en plural" es tan opcional como "Nombre" - omitirlo no debe
     * dejar ninguna fila huérfana para el labelKey '.plural'.
     */
    public function test_creating_an_entity_without_a_plural_label_writes_nothing_to_the_label_table(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $row = $this->connection->fetchAssociative(
            "SELECT 1 FROM xplaya_label WHERE label_key = 'Vendor.plural'",
        );
        self::assertFalse($row);
    }

    /**
     * Singular y plural son dos filas independientes - pasar uno sin el
     * otro no debe sembrar ni pisar el que falta.
     */
    public function test_creating_an_entity_with_only_a_plural_label_does_not_touch_the_singular_key(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', labelPlural: 'Proveedores');

        $row = $this->connection->fetchAssociative(
            "SELECT 1 FROM xplaya_label WHERE label_key = 'Vendor' AND locale = 'es_ES'",
        );
        self::assertFalse($row);
    }

    public function test_adding_a_nullable_field_is_instant_and_verified(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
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

    /**
     * Mismo "Nombre" opcional que createEntity(), esta vez para
     * field_new.html.twig - retrocompatibilidad corregida en la misma
     * ronda: ese formulario ya tenía un campo "Nombre del campo" pero su
     * <input> no tenía `name`, así que el valor se descartaba entero (ver
     * el comentario que reemplazó en field_new.html.twig). El labelKey
     * ('Entity.field') es el mismo que Http\Labels::field() ya resuelve.
     */
    public function test_adding_a_field_seeds_its_label_when_given_one(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true, label: 'CUIT');

        $row = $this->connection->fetchAssociative(
            "SELECT label FROM xplaya_label WHERE label_key = 'Vendor.taxId' AND locale = 'es_ES'",
        );
        self::assertNotFalse($row);
        self::assertSame('CUIT', $row['label']);
    }

    /**
     * Mismo plural que createEntity() (B029, "estandariza ... también
     * label plural" en la creación de un campo) - labelKey
     * 'Entity.field.plural'. Todavía no existe un
     * Http\Labels::fieldPlural() que lo resuelva (nada lo consume aún) -
     * este test solo confirma que la fila queda sembrada para cuando
     * haga falta.
     */
    public function test_adding_a_field_seeds_its_plural_label_when_given_one(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true, labelPlural: 'CUITs');

        $row = $this->connection->fetchAssociative(
            "SELECT label FROM xplaya_label WHERE label_key = 'Vendor.taxId.plural' AND locale = 'es_ES'",
        );
        self::assertNotFalse($row);
        self::assertSame('CUITs', $row['label']);
    }

    /**
     * "Nombre del campo en plural" es opcional, igual que su singular -
     * omitirlo no debe dejar ninguna fila huérfana para el labelKey
     * '.plural'.
     */
    public function test_adding_a_field_without_a_plural_label_writes_nothing_to_the_label_table(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        $row = $this->connection->fetchAssociative(
            "SELECT 1 FROM xplaya_label WHERE label_key = 'Vendor.taxId.plural'",
        );
        self::assertFalse($row);
    }

    /**
     * setLabel() (interno, ver su docblock - a pedido de Cristian, editar
     * una etiqueta ya puesta es trabajo exclusivo del CRUD genérico de
     * Label, no de esta clase) usa `upsert()`, no un INSERT liso: sembrar
     * el labelKey base no debe chocar con una fila que YA exista con esa
     * clave+locale (por ejemplo, cargada a mano desde entities/Label antes
     * de que la entidad existiera) - debe actualizarla, no duplicarla.
     */
    public function test_creating_an_entity_updates_a_preexisting_label_row_instead_of_duplicating_it(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_label (id, label_key, locale, label, created_at, modified_at, deleted)
             VALUES ('lbl-1', 'Vendor', 'es_ES', 'Provisorio', NOW(), NOW(), 0)",
        );

        $this->synchronizer->createEntity('Vendor', 'vendor', label: 'Proveedor');

        $rows = $this->connection->fetchAllAssociative(
            "SELECT label FROM xplaya_label WHERE label_key = 'Vendor' AND locale = 'es_ES'",
        );
        self::assertCount(1, $rows, 'uq_label_key_locale debe evitar una segunda fila para la misma clave+locale');
        self::assertSame('Proveedor', $rows[0]['label']);
    }

    /**
     * uq_label_key_locale no incluye `deleted` (database/schema.sql
     * sección 8) - un INSERT liso chocaría contra una fila soft-deleted en
     * vez de revivirla. Mismo patrón ya probado en otros catálogos
     * (RolePermissionAdminGateway). Escenario real: alguien borró a mano
     * ese labelKey desde Label antes de que la entidad existiera.
     */
    public function test_creating_an_entity_revives_a_soft_deleted_label_row_for_the_same_key(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_label (id, label_key, locale, label, created_at, modified_at, deleted)
             VALUES ('lbl-1', 'Vendor', 'es_ES', 'Viejo', NOW(), NOW(), 1)",
        );

        $this->synchronizer->createEntity('Vendor', 'vendor', label: 'Proveedor (revivido)');

        $row = $this->connection->fetchAssociative(
            "SELECT label, deleted FROM xplaya_label WHERE label_key = 'Vendor' AND locale = 'es_ES'",
        );
        self::assertNotFalse($row);
        self::assertSame('Proveedor (revivido)', $row['label']);
        self::assertSame(0, (int) $row['deleted']);
    }

    /**
     * Un "Nombre" ausente u omitido no debe tocar una fila que ya exista
     * para ese labelKey (por ejemplo, cargada a mano desde entities/Label
     * antes de crear la entidad) - ver el docblock de setLabel().
     */
    public function test_creating_an_entity_without_a_label_does_not_touch_a_preexisting_row(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO xplaya_label (id, label_key, locale, label, created_at, modified_at, deleted)
             VALUES ('lbl-1', 'Vendor', 'es_ES', 'Ya existe', NOW(), NOW(), 0)",
        );

        $this->synchronizer->createEntity('Vendor', 'vendor');

        $row = $this->connection->fetchAssociative(
            "SELECT label FROM xplaya_label WHERE label_key = 'Vendor' AND locale = 'es_ES'",
        );
        self::assertNotFalse($row);
        self::assertSame('Ya existe', $row['label']);
    }

    public function test_a_not_null_field_without_a_default_is_rejected_before_touching_the_database(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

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
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'active', 'active', FieldType::Bool, nullable: false, defaultValue: '1');

        $this->connection->executeStatement(
            "INSERT INTO xplaya_vendor (id, created_at, modified_at, deleted) VALUES ('vend-1', NOW(), NOW(), 0)",
        );
        $active = $this->connection->fetchOne('SELECT active FROM xplaya_vendor WHERE id = ?', ['vend-1']);
        self::assertSame(1, (int) $active, 'MariaDB fills the explicit default on the row inserted above');
    }

    public function test_id_field_type_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        try {
            $this->synchronizer->addField('Vendor', 'xId', 'x_id', FieldType::Id, nullable: true);
            self::fail('expected FieldType::Id to be rejected');
        } catch (\InvalidArgumentException) {
            // expected
        }
    }

    /**
     * B007: a diferencia de Id, Enum SÍ es soportado - nace siempre
     * anulable, sin valor por defecto (el catálogo se carga después, ver
     * SchemaSynchronizer::addEnumValue()), como un VARCHAR(100) normal.
     */
    public function test_enum_field_is_accepted_when_nullable_without_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'status', 'status', FieldType::Enum, nullable: true);

        $column = $this->connection->fetchAssociative(
            "SELECT IS_NULLABLE, COLUMN_TYPE FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'status'",
        );
        self::assertNotFalse($column);
        self::assertSame('YES', $column['IS_NULLABLE']);
        self::assertStringContainsStringIgnoringCase('varchar(100)', $column['COLUMN_TYPE']);

        self::assertNotNull($this->entities->get('Vendor')->fieldByLogicalName('status'));
    }

    public function test_enum_field_cannot_be_not_null_at_creation(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        try {
            $this->synchronizer->addField('Vendor', 'status', 'status', FieldType::Enum, nullable: false, defaultValue: 'not_started');
            self::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertNotContains('status', $columns, 'the rejected field must never reach the database');
    }

    public function test_enum_field_cannot_have_a_default_at_creation(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        try {
            $this->synchronizer->addField('Vendor', 'status', 'status', FieldType::Enum, nullable: true, defaultValue: 'not_started');
            self::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // expected
        }
    }

    public function test_adding_a_field_to_an_unknown_entity_is_rejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->synchronizer->addField('NotAnEntity', 'x', 'x', FieldType::String, nullable: true);
    }

    public function test_the_same_field_cannot_be_added_twice(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        $this->expectException(\LogicException::class);
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id_2', FieldType::String, nullable: true);
    }

    /**
     * The point of the whole chain: once created, a DB-defined
     * entity is not a special case anywhere else - DataAccess reads and
     * writes it through the same permission engine as Account or Task,
     * because both now arrive through the same EntityMetaProviderInterface
     * (CompositeEntityMetaProvider).
     */
    public function test_a_created_entity_is_fully_usable_through_the_real_permission_engine(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        // No manual INSERT into xplaya_role_permission here anymore:
        // role-admin carries grants_full_entity_access=1 in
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
     * access to an entity it was never granted.
     */
    public function test_creating_an_entity_grants_full_access_only_to_flagged_roles(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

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
     * El buscador de los modals de selección de un registro foráneo busca
     * "%término%" y no solo en la primera columna del listado: con el listado
     * empezando por otro campo, "Cri" debe encontrar el registro "Cristian".
     */
    public function test_search_label_finds_a_partial_name_even_when_the_list_does_not_start_with_name(): void
    {
        $this->synchronizer->createEntity('Persona', 'persona');
        $this->synchronizer->addField('Persona', 'ciudad', 'ciudad', FieldType::String, nullable: true);
        $this->synchronizer->setListColumns('Persona', ['ciudad', 'name']);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $cristian = $this->dataAccess->create('Persona', ['name' => 'Cristian', 'ciudad' => 'Santiago'], $camila);
        $this->dataAccess->create('Persona', ['name' => 'Ana', 'ciudad' => 'Temuco'], $camila);

        $porNombre = array_map(static fn (array $row): string => $row['id'], $this->dataAccess->searchLabel('Persona', 'Cri', $camila)->rows);
        self::assertSame([$cristian], $porNombre);

        $enMedio = array_map(static fn (array $row): string => $row['id'], $this->dataAccess->searchLabel('Persona', 'stia', $camila)->rows);
        self::assertSame([$cristian], $enMedio, 'el criterio es %criterio%, no solo el inicio');

        $porColumnaDelListado = array_map(static fn (array $row): string => $row['id'], $this->dataAccess->searchLabel('Persona', 'Temu', $camila)->rows);
        self::assertCount(1, $porColumnaDelListado, 'la primera columna del listado sigue siendo buscable');
    }

    /**
     * Reproduce el caso real que reportó Cristian - una relación
     * HasMany sin junction (Hijo BelongsTo Padre via "papaId"/papa_id) - y
     * confirmar que searchLabel() con excludeRelatedToType/Id (lo que llama
     * el picker de "Seleccionar registros relacionados") deja afuera los
     * Hijo que ya apuntan al Padre consultado, sin tocar los demás.
     */
    public function test_search_label_excludes_records_already_pointing_at_the_given_relation_source(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');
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
     * Una relación inexistente entre las dos entidades no debe
     * tumbar la búsqueda - se degrada a un resultado sin filtrar, igual que
     * ya hace sin campo etiqueta legible o sin término todavía.
     */
    public function test_search_label_degrades_gracefully_when_the_exclude_relation_does_not_exist(): void
    {
        $this->synchronizer->createEntity('Hijo', 'hijo');
        $this->synchronizer->createEntity('Otro', 'otro');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $hijoId = $this->dataAccess->create('Hijo', ['name' => 'Hijo Cualquiera'], $camila);

        // 'Hijo' no tiene ninguna relación BelongsTo hacia 'Otro' - una
        // petición mal armada o desactualizada no debe tirar un 500, tiene
        // que comportarse como una búsqueda normal sin filtrar.
        $result = $this->dataAccess->searchLabel('Hijo', '', $camila, 20, 'Otro', 'cualquier-id');

        self::assertContains($hijoId, array_map(static fn (array $row): string => $row['id'], $result->rows));
    }

    /**
     * El switch "Solo disponibles" (onlyUnassignedTo) es más
     * estricto que la exclusión anterior - no sólo saca lo que ya
     * pertenece al Padre consultado, sino cualquier Hijo ya asignado a
     * OTRO Padre, para no reasignarlo sin querer desde el picker.
     */
    public function test_search_label_only_unassigned_excludes_records_already_pointing_at_any_source(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');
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

    // ------------------------------------------------------------------
    // B005 - Self-relations y relaciones múltiples entre el mismo par.
    // "El caso simple primero" (self-relation prohibida, una sola relación
    // por par) regía desde el principio - esta ronda saca las dos
    // restricciones a la vez, porque una self-relation sin la segunda ya
    // sería degenerada (solo tendría sentido una jerarquía por entidad).
    // ------------------------------------------------------------------

    public function test_creating_a_self_relation_is_allowed(): void
    {
        $this->synchronizer->createEntity('Categoria', 'categoria');

        $this->synchronizer->createRelation('Categoria', 'Categoria', 'padre', 'hijos', 'padre_id');

        $categoria = $this->entities->get('Categoria');
        $padre = $categoria->relation('padre');
        $hijos = $categoria->relation('hijos');

        self::assertNotNull($padre);
        self::assertSame(RelationType::BelongsTo, $padre->type);
        self::assertSame('Categoria', $padre->targetEntity);

        self::assertNotNull($hijos);
        self::assertSame(RelationType::HasMany, $hijos->type);
        self::assertSame('Categoria', $hijos->targetEntity);

        self::assertSame('padre_id', $categoria->columnFor('padreId'));
    }

    /**
     * Mismo motivo que la versión ManyToMany de este test: los dos
     * RelationDefinition de una self-relation caen sobre la MISMA
     * entidad, así que no pueden compartir nombre.
     */
    public function test_creating_a_self_relation_with_the_same_name_on_both_sides_is_rejected(): void
    {
        $this->synchronizer->createEntity('Categoria', 'categoria');

        $this->expectException(\LogicException::class);
        $this->synchronizer->createRelation('Categoria', 'Categoria', 'igual', 'igual', 'igual_id');
    }

    public function test_creating_a_second_relation_between_the_same_pair_is_allowed(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');
        $this->synchronizer->createRelation('Hijo', 'Padre', 'papa', 'hijos', 'papa_id');

        // Segunda relación entre el MISMO par ('Hijo', 'Padre'), con otro
        // nombre y otra columna - antes rechazada por existsBetween(),
        // ahora permitida.
        $this->synchronizer->createRelation('Hijo', 'Padre', 'padrino', 'ahijados', 'padrino_id');

        self::assertNotNull($this->entities->get('Hijo')->relation('padrino'));
        self::assertNotNull($this->entities->get('Padre')->relation('ahijados'));
        // La primera relación sigue intacta - no se pisan entre sí.
        self::assertNotNull($this->entities->get('Hijo')->relation('papa'));
        self::assertNotNull($this->entities->get('Padre')->relation('hijos'));
    }

    /**
     * El caso real que justifica sacar la regla de un solo relación por
     * par: DOS self-relations distintas sobre la misma entidad
     * ("padre"/"hijos" y "revisor"/"revisados"), cada una con su propia
     * columna FK. Antes de esta ronda, Access\DataAccess::fkColumnFor()
     * encontraba la columna FK buscando "la" relación BelongsTo que
     * apunta de vuelta a la entidad de origen - con dos BelongsTo
     * apuntando a la MISMA entidad, esa búsqueda es ambigua y podía
     * devolver la columna equivocada en silencio. Este test prueba que
     * relate() resuelve cada relación por su propia columna
     * (RelationDefinition::$counterpartName), nunca por una búsqueda a
     * ciegas - si el fix se rompiera, "hijos" y "revisados" devolverían
     * las mismas filas (las de la columna que la búsqueda ambigua elija
     * primero) en vez de cada una las suyas.
     */
    public function test_relate_resolves_the_correct_fk_column_with_two_self_relations_on_the_same_entity(): void
    {
        $this->synchronizer->createEntity('Categoria', 'categoria');
        $this->synchronizer->createRelation('Categoria', 'Categoria', 'padre', 'hijos', 'padre_id');
        $this->synchronizer->createRelation('Categoria', 'Categoria', 'revisor', 'revisados', 'revisor_id');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $raiz = $this->dataAccess->create('Categoria', ['name' => 'Raíz'], $camila);
        $hijaUno = $this->dataAccess->create('Categoria', ['name' => 'Hija Uno', 'padreId' => $raiz], $camila);
        $hijaDos = $this->dataAccess->create('Categoria', ['name' => 'Hija Dos', 'padreId' => $raiz, 'revisorId' => $hijaUno], $camila);

        $hijos = $this->dataAccess->relate('Categoria', $raiz, 'hijos', new QueryCriteria(), $camila);
        $hijosIds = array_map(static fn (array $row): string => $row['id'], $hijos->rows);
        self::assertEqualsCanonicalizing([$hijaUno, $hijaDos], $hijosIds, 'via padre_id');

        $revisados = $this->dataAccess->relate('Categoria', $hijaUno, 'revisados', new QueryCriteria(), $camila);
        $revisadosIds = array_map(static fn (array $row): string => $row['id'], $revisados->rows);
        self::assertSame([$hijaDos], $revisadosIds, 'via revisor_id - nunca via padre_id, aunque ambas apunten a Categoria');
    }

    /**
     * Regresión puntual: `CompositeEntityMetaProvider::
     * withRelationButtonOverrides()` reconstruye un `RelationDefinition`
     * nuevo para pisar SOLO los dos flags de botón (B048) - si esa
     * reconstrucción olvidara `$counterpartName`, la relación con el
     * override perdería la columna FK exacta que `relate()` necesita
     * (B005) y volvería a fallar/adivinar. Self-relation a propósito:
     * es el caso donde adivinar mal se nota.
     */
    public function test_relation_button_layout_override_does_not_break_fk_resolution_on_a_self_relation(): void
    {
        $this->synchronizer->createEntity('Categoria', 'categoria');
        $this->synchronizer->createRelation('Categoria', 'Categoria', 'padre', 'hijos', 'padre_id');
        $this->synchronizer->createRelation('Categoria', 'Categoria', 'revisor', 'revisados', 'revisor_id');

        // La pantalla siempre manda el estado COMPLETO de las relaciones
        // elegibles: las dos de esta entidad, no solo la que se pisa.
        $this->synchronizer->setRelationButtonLayout('Categoria', [
            'hijos' => ['showCreateButton' => false, 'showAttachButton' => true],
            'revisados' => ['showCreateButton' => null, 'showAttachButton' => null],
        ]);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $raiz = $this->dataAccess->create('Categoria', ['name' => 'Raíz'], $camila);
        $hija = $this->dataAccess->create('Categoria', ['name' => 'Hija', 'padreId' => $raiz], $camila);

        $hijos = $this->dataAccess->relate('Categoria', $raiz, 'hijos', new QueryCriteria(), $camila);
        $hijosIds = array_map(static fn (array $row): string => $row['id'], $hijos->rows);
        self::assertSame([$hija], $hijosIds, 'el override de botón no debe romper la resolución de la columna FK');
    }

    public function test_a_relation_can_show_its_children_as_an_editable_grid(): void
    {
        $this->synchronizer->createEntity('Categoria', 'categoria');
        $this->synchronizer->createRelation('Categoria', 'Categoria', 'padre', 'hijos', 'padre_id');

        $this->synchronizer->setRelationButtonLayout('Categoria', [
            'hijos' => ['showCreateButton' => null, 'showAttachButton' => null, 'gridEdit' => true],
        ]);
        self::assertTrue($this->entities->get('Categoria')->relation('hijos')->gridEdit);

        // Es lo único configurado: volver a la tabla borra la fila.
        $this->synchronizer->setRelationButtonLayout('Categoria', [
            'hijos' => ['showCreateButton' => null, 'showAttachButton' => null],
        ]);
        self::assertFalse($this->entities->get('Categoria')->relation('hijos')->gridEdit);
    }

    public function test_the_editable_grid_is_refused_on_a_relation_that_is_not_one_to_many(): void
    {
        $this->synchronizer->createEntity('Persona', 'persona');
        $this->synchronizer->createEntity('Perfil', 'perfil');
        $this->synchronizer->createOneToOneRelation('Perfil', 'Persona', 'persona', 'perfil', 'persona_id');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setRelationButtonLayout('Persona', [
            'perfil' => ['showCreateButton' => null, 'showAttachButton' => null, 'gridEdit' => true],
        ]);
    }

    public function test_relation_panels_can_be_hidden_and_ordered(): void
    {
        $this->synchronizer->createEntity('Categoria', 'categoria');
        $this->synchronizer->createRelation('Categoria', 'Categoria', 'padre', 'hijos', 'padre_id');
        $this->synchronizer->createRelation('Categoria', 'Categoria', 'revisor', 'revisados', 'revisor_id');

        $this->synchronizer->setRelationButtonLayout('Categoria', [
            'hijos' => ['showCreateButton' => null, 'showAttachButton' => null, 'visible' => false, 'position' => 1],
            'revisados' => ['showCreateButton' => null, 'showAttachButton' => null, 'visible' => true, 'position' => 0],
        ]);

        $relations = [];
        foreach ($this->entities->get('Categoria')->relations as $relation) {
            $relations[$relation->name] = $relation;
        }
        self::assertFalse($relations['hijos']->visible);
        self::assertSame(1, $relations['hijos']->position);
        self::assertTrue($relations['revisados']->visible);
        self::assertSame(0, $relations['revisados']->position);

        // Volver a los valores por defecto borra la fila.
        $this->synchronizer->setRelationButtonLayout('Categoria', [
            'hijos' => ['showCreateButton' => null, 'showAttachButton' => null],
            'revisados' => ['showCreateButton' => null, 'showAttachButton' => null],
        ]);
        foreach ($this->entities->get('Categoria')->relations as $relation) {
            if ($relation->name === 'hijos') {
                self::assertTrue($relation->visible);
                self::assertNull($relation->position);
            }
        }
    }

    public function test_one_to_one_relation_can_be_hidden_and_ordered(): void
    {
        $this->synchronizer->createEntity('Person', 'person');
        $this->synchronizer->createEntity('Passport', 'passport');
        $this->synchronizer->createOneToOneRelation('Passport', 'Person', 'person', 'passport', 'person_id');

        $this->synchronizer->setRelationButtonLayout('Person', [
            'passport' => ['showCreateButton' => null, 'showAttachButton' => null, 'visible' => false, 'position' => 0],
        ]);

        foreach ($this->entities->get('Person')->relations as $relation) {
            if ($relation->name === 'passport') {
                self::assertFalse($relation->visible);
            }
        }
    }

    // ------------------------------------------------------------------
    // B005: Uno a Uno (createOneToOneRelation())
    // ------------------------------------------------------------------

    public function test_creating_a_one_to_one_relation_is_allowed(): void
    {
        $this->synchronizer->createEntity('Person', 'person');
        $this->synchronizer->createEntity('Passport', 'passport');

        $this->synchronizer->createOneToOneRelation('Passport', 'Person', 'owner', 'passport', 'owner_id');

        $passport = $this->entities->get('Passport');
        $person = $this->entities->get('Person');

        $owner = $passport->relation('owner');
        $passportOnPerson = $person->relation('passport');

        self::assertNotNull($owner);
        self::assertSame(RelationType::BelongsTo, $owner->type, 'el lado con la columna FK sigue siendo un BelongsTo comun, igual que Uno a Muchos');
        self::assertSame('Person', $owner->targetEntity);

        self::assertNotNull($passportOnPerson);
        self::assertSame(RelationType::HasOne, $passportOnPerson->type, 'el lado reciproco es HasOne, no HasMany');
        self::assertSame('Passport', $passportOnPerson->targetEntity);

        self::assertSame('owner_id', $passport->columnFor('ownerId'));

        $indexes = $this->connection->fetchAllAssociative('SHOW INDEX FROM xplaya_passport WHERE Column_name = ?', ['owner_id']);
        self::assertNotEmpty($indexes, 'la columna FK debe tener un indice');
        self::assertSame('0', (string) $indexes[0]['Non_unique'], 'el indice sobre la columna FK debe ser UNIQUE - es lo que distingue Uno a Uno de Uno a Muchos');
    }

    /**
     * Mismo motivo que la version Uno a Muchos de este test: los dos
     * RelationDefinition de una self-relation caen sobre la MISMA
     * entidad, asi que no pueden compartir nombre - tambien vale para
     * Uno a Uno.
     */
    public function test_creating_a_one_to_one_relation_with_the_same_name_on_both_sides_is_rejected(): void
    {
        $this->synchronizer->createEntity('Empleado', 'empleado');

        $this->expectException(\LogicException::class);
        $this->synchronizer->createOneToOneRelation('Empleado', 'Empleado', 'igual', 'igual', 'igual_id');
    }

    /**
     * La razon de ser de Uno a Uno frente a Uno a Muchos: la base
     * rechaza un segundo registro que apunte al mismo "uno", algo que
     * Uno a Muchos permite sin problema. Sin el UNIQUE KEY que
     * createOneToOneRelation() agrega (SchemaGatewayInterface::
     * addUniqueKey()), esta prueba fallaria (el segundo create()
     * pasaria sin error).
     */
    public function test_one_to_one_relation_enforces_uniqueness_at_the_database_level(): void
    {
        $this->synchronizer->createEntity('Person', 'person');
        $this->synchronizer->createEntity('Passport', 'passport');
        $this->synchronizer->createOneToOneRelation('Passport', 'Person', 'owner', 'passport', 'owner_id');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $ana = $this->dataAccess->create('Person', ['name' => 'Ana'], $camila);
        $this->dataAccess->create('Passport', ['name' => 'Pasaporte 1', 'ownerId' => $ana], $camila);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->dataAccess->create('Passport', ['name' => 'Pasaporte 2', 'ownerId' => $ana], $camila);
    }

    /**
     * relate() sobre el lado HasOne usa el mismo camino que un HasMany
     * sin junction (relateViaForeignKey(), via $counterpartName) - este
     * test prueba que efectivamente encuentra el unico registro
     * relacionado, y una lista vacia cuando todavia no hay ninguno,
     * sin que haga falta ningun cambio en el motor para "capar" el
     * resultado a un elemento (la restriccion UNIQUE en la base ya lo
     * garantiza sola).
     */
    public function test_relate_resolves_the_has_one_side_of_a_one_to_one_relation(): void
    {
        $this->synchronizer->createEntity('Person', 'person');
        $this->synchronizer->createEntity('Passport', 'passport');
        $this->synchronizer->createOneToOneRelation('Passport', 'Person', 'owner', 'passport', 'owner_id');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $ana = $this->dataAccess->create('Person', ['name' => 'Ana'], $camila);
        $bruno = $this->dataAccess->create('Person', ['name' => 'Bruno'], $camila);
        $pasaporte = $this->dataAccess->create('Passport', ['name' => 'Pasaporte de Ana', 'ownerId' => $ana], $camila);

        $sinPasaporte = $this->dataAccess->relate('Person', $bruno, 'passport', new QueryCriteria(), $camila);
        self::assertSame([], $sinPasaporte->rows, 'Bruno todavia no tiene pasaporte asociado');

        $conPasaporte = $this->dataAccess->relate('Person', $ana, 'passport', new QueryCriteria(), $camila);
        $ids = array_map(static fn (array $row): string => $row['id'], $conPasaporte->rows);
        self::assertSame([$pasaporte], $ids);
    }

    // ------------------------------------------------------------------
    // Editar/borrar una entidad, campo o relación ya creados
    // ------------------------------------------------------------------

    public function test_deleting_an_entity_hides_it_but_keeps_the_table_and_its_data(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $vendorId = $this->dataAccess->create('Vendor', ['name' => 'Acme'], $camila);

        $this->synchronizer->deleteEntity('Vendor');

        self::assertFalse($this->entities->has('Vendor'), 'CLAUDE.md regla 9: deleted = 1 la saca de EntityMeta, nunca DROP TABLE');

        $definition = $this->connection->fetchAssociative('SELECT deleted FROM xplaya_entity_definition WHERE name = ?', ['Vendor']);
        self::assertSame(1, (int) $definition['deleted']);

        $tables = $this->connection->fetchFirstColumn("SHOW TABLES LIKE 'xplaya_vendor'");
        self::assertNotEmpty($tables, 'la tabla física sigue existiendo - borrado lógico, nunca DROP TABLE');

        $row = $this->connection->fetchAssociative('SELECT name FROM xplaya_vendor WHERE id = ?', [$vendorId]);
        self::assertNotFalse($row, 'los datos ya creados siguen intactos');
        self::assertSame('Acme', $row['name']);
    }

    public function test_deleting_a_code_defined_entity_is_rejected(): void
    {
        // 'Task' y no 'Account': Account dejó de estar definida en código
        // (database/schema.sql, sección 5c) - deleteEntity('Account') hoy
        // es una operación legítima, no la que este test cubre. 'Task'
        // sigue siendo EntityRegistry de punta a punta, así que sigue
        // probando exactamente lo que el nombre del test promete.
        $this->expectException(\LogicException::class);
        $this->synchronizer->deleteEntity('Task');
    }

    /**
     * Account y Contact dejaron de estar definidas en código (pasaron a ser
     * entidades de usuario, database/schema.sql sección 5c) - este test
     * cubre exactamente esa conversión: isCodeDefined() en false,
     * isManaged() en true, y un campo nuevo se puede agregar donde antes
     * (sin fila en entity_definition) ni siquiera existía la entidad para
     * el motor de esquema.
     */
    public function test_account_is_no_longer_code_defined_but_is_now_a_managed_user_entity(): void
    {
        self::assertFalse($this->synchronizer->isCodeDefined('Account'));
        self::assertTrue($this->synchronizer->isManaged('Account'));
        self::assertTrue($this->synchronizer->isCustomizable('Account'));

        $this->synchronizer->addField('Account', 'taxId', 'tax_id', FieldType::String, nullable: true);

        $account = $this->entities->get('Account');
        self::assertNotNull($account->fieldByLogicalName('taxId'));

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_account'",
        );
        self::assertContains('tax_id', $columns);
    }

    /**
     * La relación Contact.account (BelongsTo) que ContactDefinition
     * declaraba a mano se reconstruyó reusando la columna account_id ya
     * existente (sin ALTER TABLE) - este test confirma que sigue
     * resolviendo en las dos direcciones después de la conversión: como
     * HasMany desde Account ("contacts", ahora basada en la FK, ya no en
     * el viejo account_contact) y como BelongsTo desde Contact ("account").
     */
    public function test_contact_account_relation_survives_the_conversion_to_user_entities(): void
    {
        $account = $this->entities->get('Account');
        $contact = $this->entities->get('Contact');

        self::assertNotNull($account->relation('contacts'));
        self::assertNotNull($contact->relation('account'));
        self::assertSame('account_id', $contact->columnFor('accountId'));

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $contacts = $this->dataAccess->relate('Account', 'acct-andes-sur', 'contacts', new QueryCriteria(), $camila);

        self::assertCount(1, $contacts->rows);
        self::assertSame('Javiera', $contacts->rows[0]['firstName']);
    }

    public function test_deleting_an_unknown_entity_is_rejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->synchronizer->deleteEntity('NotAnEntity');
    }

    public function test_deleting_a_field_hides_it_but_keeps_the_column_and_its_data(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $vendorId = $this->dataAccess->create('Vendor', ['name' => 'Acme', 'taxId' => '123'], $camila);

        $this->synchronizer->deleteField('Vendor', 'taxId');

        self::assertNull($this->entities->get('Vendor')->fieldByLogicalName('taxId'), 'el campo deja de existir para EntityMeta');

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertContains('tax_id', $columns, 'la columna física sigue existiendo - borrado lógico, nunca DROP COLUMN');

        $value = $this->connection->fetchOne('SELECT tax_id FROM xplaya_vendor WHERE id = ?', [$vendorId]);
        self::assertSame('123', $value, 'el dato ya escrito sigue intacto');
    }

    public function test_deleting_an_unknown_field_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->deleteField('Vendor', 'notAField');
    }

    /**
     * La clave única de la tabla de campos cuenta las filas borradas. El
     * rechazo tiene que llegar ANTES del ALTER TABLE: si no, la columna
     * física quedaba creada sin ningún campo que la use.
     */
    public function test_adding_a_field_with_a_deleted_logical_name_is_rejected_before_creating_any_column(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'total', 'total', FieldType::Decimal, nullable: true);
        $this->synchronizer->deleteField('Vendor', 'total');

        try {
            $this->synchronizer->addField('Vendor', 'total', 'total_moneda', FieldType::Decimal, nullable: true);
            self::fail('debía rechazar un nombre lógico de un campo borrado');
        } catch (\LogicException $e) {
            self::assertStringContainsString('fue borrado', $e->getMessage());
        }

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertNotContains('total_moneda', $columns, 'no debe quedar una columna huérfana');
    }

    public function test_add_currency_field_rejects_a_clash_on_any_of_its_three_names_without_creating_the_first(): void
    {
        $this->synchronizer->createEntity('Venta', 'venta');
        $this->synchronizer->addField('Venta', 'totalConvertido', 'total_convertido', FieldType::Decimal, nullable: true);
        $this->synchronizer->deleteField('Venta', 'totalConvertido');

        try {
            $this->synchronizer->addCurrencyField('Venta', 'total', 'total_moneda');
            self::fail('debía rechazar el paquete completo');
        } catch (\LogicException $e) {
            self::assertStringContainsString('totalConvertido', $e->getMessage());
        }

        self::assertNull(
            $this->entities->get('Venta')->fieldByLogicalName('total'),
            'el monto no debe haberse creado si otro nombre del paquete choca',
        );
    }

    /**
     * Decisión explícita de Cristian: borrar el campo FK de una
     * relación ACTIVA no bloquea ni se cascadea. La relación sigue viva en
     * xplaya_relation_definition y en meta.relations - solo el campo
     * desaparece de meta.fields.
     */
    public function test_deleting_a_relations_fk_field_does_not_touch_the_relation(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');
        $this->synchronizer->createRelation('Hijo', 'Padre', 'papa', 'hijos', 'papa_id');

        $this->synchronizer->deleteField('Hijo', 'papaId');

        self::assertNull($this->entities->get('Hijo')->fieldByLogicalName('papaId'), 'el campo FK ya no está en meta.fields');
        self::assertNotNull($this->entities->get('Hijo')->relation('papa'), 'la relación sigue viva - sin cascada');

        $relation = $this->connection->fetchAssociative('SELECT deleted FROM xplaya_relation_definition WHERE many_entity = ?', ['Hijo']);
        self::assertSame(0, (int) $relation['deleted']);
    }

    public function test_deleting_a_relation_leaves_its_fk_field_untouched(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');
        $this->synchronizer->createRelation('Hijo', 'Padre', 'papa', 'hijos', 'papa_id');

        // B005: el pedido se identifica por (entidad, nombre de relación),
        // no por par - puede pedirse desde cualquiera de los dos lados,
        // usando el nombre tal como aparece en SU PROPIO meta.
        $this->synchronizer->deleteRelation('Padre', 'hijos');

        self::assertNull($this->entities->get('Hijo')->relation('papa'), 'la relación ya no existe en meta.relations');
        self::assertNull($this->entities->get('Padre')->relation('hijos'), 'tampoco del lado "uno"');

        self::assertNotNull(
            $this->entities->get('Hijo')->fieldByLogicalName('papaId'),
            'decisión de Cristian: el campo FK queda como campo normal, no se borra',
        );

        $relation = $this->connection->fetchAssociative('SELECT deleted FROM xplaya_relation_definition WHERE many_entity = ?', ['Hijo']);
        self::assertSame(1, (int) $relation['deleted']);
    }

    /**
     * B005: pedido desde el OTRO lado del par (el "muchos", con el nombre
     * BelongsTo) - findByName() no distingue de qué lado se pregunta.
     */
    public function test_deleting_a_relation_from_the_belongs_to_side_works_too(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');
        $this->synchronizer->createRelation('Hijo', 'Padre', 'papa', 'hijos', 'papa_id');

        $this->synchronizer->deleteRelation('Hijo', 'papa');

        self::assertNull($this->entities->get('Hijo')->relation('papa'));
        self::assertNull($this->entities->get('Padre')->relation('hijos'));
    }

    public function test_deleting_an_unknown_relation_is_rejected(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');

        $this->expectException(\LogicException::class);
        $this->synchronizer->deleteRelation('Padre', 'hijos');
    }

    public function test_editing_a_field_updates_default_value_and_personal_data(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'active', 'active', FieldType::Bool, nullable: false, defaultValue: '1');

        $this->synchronizer->editField('Vendor', 'active', newDefaultValue: '0', isPersonalData: true, relaxToNullable: false);

        $column = $this->connection->fetchAssociative(
            "SELECT COLUMN_DEFAULT FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'active'",
        );
        self::assertSame('0', $column['COLUMN_DEFAULT']);

        $field = $this->connection->fetchAssociative('SELECT default_value, is_personal_data FROM xplaya_field_definition WHERE column_name = ?', ['active']);
        self::assertSame('0', $field['default_value']);
        self::assertSame(1, (int) $field['is_personal_data']);

        // regla 11: nombre lógico y tipo no se tocaron.
        $field = $this->entities->get('Vendor')->fieldByLogicalName('active');
        self::assertSame('active', $field->logicalName);
        self::assertSame(FieldType::Bool, $field->type);
    }

    public function test_editing_a_field_can_relax_not_null_to_nullable(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'active', 'active', FieldType::Bool, nullable: false, defaultValue: '1');

        $this->synchronizer->editField('Vendor', 'active', newDefaultValue: '1', isPersonalData: false, relaxToNullable: true);

        $column = $this->connection->fetchAssociative(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'active'",
        );
        self::assertSame('YES', $column['IS_NULLABLE']);
        self::assertTrue($this->entities->get('Vendor')->fieldByLogicalName('active')->nullable);

        // Sin pedir requireNotNull explícitamente, un edit posterior no
        // vuelve a NOT NULL por sí solo - relaxToNullable: false por sí sola
        // no alcanza (ver el siguiente test para el sentido contrario real).
        $this->synchronizer->editField('Vendor', 'active', newDefaultValue: '1', isPersonalData: false, relaxToNullable: false);
        self::assertTrue($this->entities->get('Vendor')->fieldByLogicalName('active')->nullable, 'sigue anulable - relaxToNullable: false no es lo mismo que pedir requireNotNull');
    }

    public function test_editing_a_field_can_require_not_null_and_backfills_existing_nulls(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        // Dos filas: una con el campo cargado, otra vacía - la que importa
        // para probar el backfill.
        $this->connection->executeStatement(
            'INSERT INTO xplaya_vendor (id, tax_id, created_at, modified_at, deleted) VALUES (?, ?, NOW(), NOW(), 0)',
            ['v-1', '123'],
        );
        $this->connection->executeStatement(
            'INSERT INTO xplaya_vendor (id, tax_id, created_at, modified_at, deleted) VALUES (?, NULL, NOW(), NOW(), 0)',
            ['v-2'],
        );

        $backfilled = $this->synchronizer->editField(
            'Vendor',
            'taxId',
            newDefaultValue: '(sin dato)',
            isPersonalData: false,
            relaxToNullable: false,
            requireNotNull: true,
        );

        self::assertSame(1, $backfilled, 'solo la fila v-2 estaba en NULL');

        $column = $this->connection->fetchAssociative(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'tax_id'",
        );
        self::assertSame('NO', $column['IS_NULLABLE']);
        self::assertFalse($this->entities->get('Vendor')->fieldByLogicalName('taxId')->nullable);

        self::assertSame('123', $this->connection->fetchOne('SELECT tax_id FROM xplaya_vendor WHERE id = ?', ['v-1']), 'la fila que ya tenía dato no se toca');
        self::assertSame('(sin dato)', $this->connection->fetchOne('SELECT tax_id FROM xplaya_vendor WHERE id = ?', ['v-2']), 'la fila vacía se completa con el default');
    }

    public function test_requiring_not_null_without_a_default_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->editField('Vendor', 'taxId', newDefaultValue: null, isPersonalData: false, relaxToNullable: false, requireNotNull: true);
    }

    public function test_requiring_not_null_on_a_long_text_field_is_rejected(): void
    {
        // "Texto largo" nunca admite valor por defecto (columnas TEXT no
        // aceptan DEFAULT salvo NULL) - así que nunca puede satisfacer "NOT
        // NULL con un default explícito" tampoco. Sin JS, el checkbox ya no
        // se muestra para este tipo; esto es la defensa del lado servidor.
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'notes', 'notes', FieldType::Text, nullable: true);

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->editField('Vendor', 'notes', newDefaultValue: 'algo', isPersonalData: false, relaxToNullable: false, requireNotNull: true);
    }

    public function test_requiring_not_null_on_an_already_not_null_field_is_a_no_op(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'active', 'active', FieldType::Bool, nullable: false, defaultValue: '1');

        $backfilled = $this->synchronizer->editField('Vendor', 'active', newDefaultValue: '1', isPersonalData: false, relaxToNullable: false, requireNotNull: true);

        self::assertSame(0, $backfilled, 'ya era NOT NULL - nada para backfillear');
        self::assertFalse($this->entities->get('Vendor')->fieldByLogicalName('active')->nullable);
    }

    public function test_requiring_not_null_on_an_enum_field_is_rejected(): void
    {
        // Un Enum administrado queda siempre anulable, en la creación
        // (addField() ya lo exige) y acá: ni el DEFAULT de la columna ni el
        // backfill pasan por RowMapper::assertEnumValue() contra su
        // catálogo.
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'status', 'status', FieldType::Enum, nullable: true);

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->editField('Vendor', 'status', newDefaultValue: 'active', isPersonalData: false, relaxToNullable: false, requireNotNull: true);
    }

    public function test_editing_a_text_field_rejects_a_non_null_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'notes', 'notes', FieldType::Text, nullable: true);

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->editField('Vendor', 'notes', newDefaultValue: 'algo', isPersonalData: false, relaxToNullable: false);
    }

    public function test_editing_a_deprecated_field_is_rejected(): void
    {
        // Igual que FieldTypeChangeTest: el transporte de Messenger en test
        // es sincrónico, así que changeFieldType() ya deja el job en
        // "applied" antes de volver - sin filas que backfillear, no hace
        // falta ninguna manipulación de xplaya_schema_job.
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'oldStatus', 'old_status', FieldType::Int, nullable: true);
        $jobId = $this->synchronizer->changeFieldType('Vendor', 'oldStatus', 'status', 'status', FieldType::Text);
        $this->synchronizer->contractFieldTypeChange($jobId);

        $this->expectException(\LogicException::class);
        $this->synchronizer->editField('Vendor', 'oldStatus', newDefaultValue: null, isPersonalData: false, relaxToNullable: false);
    }

    // ------------------------------------------------------------------
    // "Requerido" - regla de negocio, separada de nullable/NOT NULL
    // ------------------------------------------------------------------

    public function test_setting_a_field_required_persists_it_without_touching_the_column(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        $this->synchronizer->setFieldRequired('Vendor', 'taxId', true, 'N/A');

        $field = $this->connection->fetchAssociative('SELECT required, required_default FROM xplaya_field_definition WHERE column_name = ?', ['tax_id']);
        self::assertSame(1, (int) $field['required']);
        self::assertSame('N/A', $field['required_default']);

        $meta = $this->entities->get('Vendor')->fieldByLogicalName('taxId');
        self::assertTrue($meta->required);
        self::assertSame('N/A', $meta->requiredDefault);

        // La columna física no se toca en absoluto - "Requerido" es una
        // regla de negocio, no un ALTER TABLE.
        $column = $this->connection->fetchAssociative(
            "SELECT IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'tax_id'",
        );
        self::assertSame('YES', $column['IS_NULLABLE'], 'setFieldRequired() nunca corre DDL');
    }

    public function test_unsetting_required_clears_it(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);
        $this->synchronizer->setFieldRequired('Vendor', 'taxId', true, 'N/A');

        $this->synchronizer->setFieldRequired('Vendor', 'taxId', false, null);

        $meta = $this->entities->get('Vendor')->fieldByLogicalName('taxId');
        self::assertFalse($meta->required);
        self::assertNull($meta->requiredDefault);
    }

    /**
     * El motivo de fondo de toda esta arquitectura: "Requerido" funciona
     * incluso en tipos que jamás podrían tener un DEFAULT real de columna -
     * "Texto largo" (MySQL/MariaDB no admite DEFAULT en TEXT) y "Lista"
     * (su valor no se valida contra ningún catálogo). required_default es
     * metadata de negocio, nunca pasa por addColumn()/modifyColumn().
     */
    public function test_a_long_text_field_can_be_required_with_a_business_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'notes', 'notes', FieldType::Text, nullable: true);

        $this->synchronizer->setFieldRequired('Vendor', 'notes', true, '(sin notas)');

        $meta = $this->entities->get('Vendor')->fieldByLogicalName('notes');
        self::assertTrue($meta->required);
        self::assertSame('(sin notas)', $meta->requiredDefault);
    }

    public function test_an_enum_field_can_be_required_with_a_business_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'status', 'status', FieldType::Enum, nullable: true);

        $this->synchronizer->setFieldRequired('Vendor', 'status', true, 'not_started');

        $meta = $this->entities->get('Vendor')->fieldByLogicalName('status');
        self::assertTrue($meta->required);
        self::assertSame('not_started', $meta->requiredDefault);
    }

    public function test_setting_required_on_an_unknown_field_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setFieldRequired('Vendor', 'notAField', true, null);
    }

    public function test_setting_required_on_a_deprecated_field_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'oldStatus', 'old_status', FieldType::Int, nullable: true);
        $jobId = $this->synchronizer->changeFieldType('Vendor', 'oldStatus', 'status', 'status', FieldType::Text);
        $this->synchronizer->contractFieldTypeChange($jobId);

        $this->expectException(\LogicException::class);
        $this->synchronizer->setFieldRequired('Vendor', 'oldStatus', true, null);
    }

    // ------------------------------------------------------------------
    // "Requerido" hecho cumplir en tiempo de escritura - Access\RowMapper,
    // a través de DataAccess::create()/update() (el mismo camino que la
    // API externa, ver Http\Controller\CreateEntityController/
    // UpdateEntityController).
    // ------------------------------------------------------------------

    public function test_create_rejects_a_missing_required_field_without_a_business_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);
        $this->synchronizer->setFieldRequired('Vendor', 'taxId', true, null);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $this->expectException(RequiredFieldMissingException::class);
        $this->dataAccess->create('Vendor', ['name' => 'Acme'], $camila);
    }

    public function test_create_autofills_a_missing_required_field_with_its_business_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);
        $this->synchronizer->setFieldRequired('Vendor', 'taxId', true, 'N/A');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Vendor', ['name' => 'Acme'], $camila);

        $vendor = $this->dataAccess->find('Vendor', $id, $camila);
        self::assertSame('N/A', $vendor['taxId'], 'sin dato, se completa con el valor de respaldo - nunca en silencio con NULL/vacío');
    }

    public function test_create_accepts_an_explicit_value_for_a_required_field_over_its_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);
        $this->synchronizer->setFieldRequired('Vendor', 'taxId', true, 'N/A');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Vendor', ['name' => 'Acme', 'taxId' => '76.123.456-7'], $camila);

        $vendor = $this->dataAccess->find('Vendor', $id, $camila);
        self::assertSame('76.123.456-7', $vendor['taxId'], 'un valor explícito nunca se pisa con el respaldo');
    }

    public function test_create_not_required_leaves_the_field_untouched_when_absent(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Vendor', ['name' => 'Acme'], $camila);

        $vendor = $this->dataAccess->find('Vendor', $id, $camila);
        self::assertNull($vendor['taxId'], 'sin "Requerido", un campo ausente sigue siendo un String opcional como cualquier otro');
    }

    /**
     * El principio de resolveTeams() ("no decir nada de un campo debe
     * dejarlo exactamente como estaba") también rige acá: update() nunca
     * fuerza un campo "Requerido" que el caller simplemente no mencionó.
     */
    public function test_update_does_not_enforce_a_required_field_absent_from_the_payload(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);
        $this->synchronizer->setFieldRequired('Vendor', 'taxId', true, null);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Vendor', ['name' => 'Acme', 'taxId' => '123'], $camila);

        // 'taxId' no viene en $changes - no debe explotar aunque sea
        // requerido y no tenga valor de respaldo.
        $this->dataAccess->update('Vendor', $id, ['name' => 'Acme Actualizado'], $camila);

        $vendor = $this->dataAccess->find('Vendor', $id, $camila);
        self::assertSame('123', $vendor['taxId'], 'ausente en el payload - queda exactamente como estaba');
        self::assertSame('Acme Actualizado', $vendor['name']);
    }

    /**
     * A diferencia del caso de arriba: un valor PRESENTE pero vaciado a
     * propósito SÍ es una intención explícita, y se valida igual que en
     * create().
     */
    public function test_update_rejects_emptying_a_required_field_without_a_business_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);
        $this->synchronizer->setFieldRequired('Vendor', 'taxId', true, null);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Vendor', ['name' => 'Acme', 'taxId' => '123'], $camila);

        $this->expectException(RequiredFieldMissingException::class);
        $this->dataAccess->update('Vendor', $id, ['taxId' => ''], $camila);
    }

    /**
     * El motivo de fondo de requiredDefault como columna separada de
     * default_value: funciona incluso en un campo Enum sin ningún valor
     * todavía cargado en su catálogo - resolveRequiredValue() nunca pasa
     * por RowMapper::assertEnumValue(), es un respaldo de negocio, no un
     * dato que el cliente mandó.
     */
    public function test_a_required_enum_field_autofills_with_its_business_default_bypassing_the_catalog(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'status', 'status', FieldType::Enum, nullable: true);
        $this->synchronizer->setFieldRequired('Vendor', 'status', true, 'not_started');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Vendor', ['name' => 'Acme'], $camila);

        $vendor = $this->dataAccess->find('Vendor', $id, $camila);
        self::assertSame('not_started', $vendor['status'], 'el catálogo sigue vacío - el respaldo se escribe igual, sin validarlo contra él');
    }

    // ------------------------------------------------------------------
    // B034 - Campo Lista: referenciar una entidad para poblar las
    // opciones en vivo, en vez del catálogo estático de B007.
    // ------------------------------------------------------------------

    public function test_set_field_enum_source_rejects_an_unknown_entity(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'office', 'office', FieldType::Enum, nullable: true);

        $this->expectException(\LogicException::class);
        $this->synchronizer->setFieldEnumSource('Vendor', 'office', 'NoExiste');
    }

    public function test_set_field_enum_source_rejects_a_non_enum_field(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->createEntity('Office', 'office_entity');
        $this->synchronizer->addField('Vendor', 'notes', 'notes', FieldType::Text, nullable: true);

        $this->expectException(\LogicException::class);
        $this->synchronizer->setFieldEnumSource('Vendor', 'notes', 'Office');
    }

    public function test_set_field_enum_source_is_reflected_in_entity_meta_and_clearing_it_restores_the_static_catalog(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->createEntity('Office', 'office_entity');
        $this->synchronizer->addField('Vendor', 'office', 'office', FieldType::Enum, nullable: true);

        // El campo ya tenía un catálogo manual cargado ANTES de apuntar a
        // una entidad fuente - debe seguir ahí, intacto, cuando se apague
        // la fuente más abajo.
        $this->synchronizer->addEnumValue('Vendor', 'office', 'central', 'Casa central');

        self::assertNull($this->entities->get('Vendor')->fieldByLogicalName('office')->enumSourceEntity);
        self::assertCount(1, $this->entities->get('Vendor')->fieldByLogicalName('office')->enumOptions);

        $this->synchronizer->setFieldEnumSource('Vendor', 'office', 'Office');

        $field = $this->entities->get('Vendor')->fieldByLogicalName('office');
        self::assertSame('Office', $field->enumSourceEntity);
        self::assertSame([], $field->enumOptions, 'con entidad fuente configurada, el catálogo estático se ignora en vez de sumarse');

        $this->synchronizer->setFieldEnumSource('Vendor', 'office', null);

        $field = $this->entities->get('Vendor')->fieldByLogicalName('office');
        self::assertNull($field->enumSourceEntity);
        self::assertCount(1, $field->enumOptions, 'apagar la fuente revive el catálogo manual tal cual estaba, sin haberlo borrado');
    }

    public function test_the_action_palette_of_any_entity_is_configurable_and_readable_back_for_the_admin_screen(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'choices', 'choices', FieldType::Enum, nullable: true);
        $this->synchronizer->addField('Vendor', 'answer', 'answer', FieldType::String, nullable: true);
        $this->synchronizer->addEnumValue('Vendor', 'choices', 'approve', 'Approve');

        self::assertNull($this->synchronizer->findFieldForEdit('Vendor', 'choices')['actionsTarget']);

        $this->synchronizer->setFieldActionsTarget('Vendor', 'choices', 'answer');
        self::assertSame('answer', $this->synchronizer->findFieldForEdit('Vendor', 'choices')['actionsTarget']);

        $this->synchronizer->setFieldActionsTarget('Vendor', 'choices', null);
        self::assertNull($this->synchronizer->findFieldForEdit('Vendor', 'choices')['actionsTarget']);
        self::assertCount(1, $this->synchronizer->enumValuesForField('Vendor', 'choices'), 'volver a lista común no borra los valores');
    }

    // ------------------------------------------------------------------
    // B040 - Configuración de layout: elegir qué campos muestra la vista
    // LISTA de una entidad, y en qué orden.
    // ------------------------------------------------------------------

    public function test_set_list_columns_rejects_an_unknown_field(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setListColumns('Vendor', ['name', 'noExiste']);
    }

    public function test_set_list_columns_rejects_a_duplicate_field(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setListColumns('Vendor', ['name', 'name']);
    }

    public function test_set_list_columns_is_reflected_in_entity_meta_and_clearing_it_restores_the_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'industry', 'industry', FieldType::String, nullable: true);

        $defaultColumns = $this->entities->get('Vendor')->layout->listFields;
        // createEntity() ya provisiona "name" y "detail"; "industry" se suma
        // acá. El ORDEN de un conjunto por defecto no se asegura: los campos
        // creados dentro del mismo segundo se desempatan por un id aleatorio
        // (SchemaGateway::findReadyFields()), así que se compara el conjunto.
        self::assertEqualsCanonicalizing(['name', 'detail', 'industry'], $defaultColumns, 'sin fila en xplaya_entity_list_layout, DbEntityMetaProvider arma el conjunto fijo de siempre');

        $this->synchronizer->setListColumns('Vendor', ['industry', 'name']);

        self::assertSame(['industry', 'name'], $this->entities->get('Vendor')->layout->listFields);

        $this->synchronizer->setListColumns('Vendor', []);

        self::assertSame($defaultColumns, $this->entities->get('Vendor')->layout->listFields, 'un array vacío vuelve al conjunto por defecto, no lo deja vacío');
    }

    // ------------------------------------------------------------------
    // Campos de búsqueda configurables por entidad.
    // ------------------------------------------------------------------

    public function test_set_search_fields_rejects_an_unknown_field(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setSearchFields('Vendor', ['noExiste']);
    }

    public function test_set_search_fields_rejects_a_duplicate_field(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setSearchFields('Vendor', ['name', 'name']);
    }

    public function test_set_search_fields_is_reflected_in_entity_meta_and_clearing_restores_the_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'industry', 'industry', FieldType::String, nullable: true);

        $defaults = $this->entities->get('Vendor')->searchFields;

        $this->synchronizer->setSearchFields('Vendor', ['industry']);
        self::assertSame(['industry'], $this->entities->get('Vendor')->searchFields);

        $this->synchronizer->setSearchFields('Vendor', []);
        self::assertSame($defaults, $this->entities->get('Vendor')->searchFields);
    }

    public function test_a_search_field_added_by_the_administrator_is_searched_by_the_list(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'industry', 'industry', FieldType::String, nullable: true);
        $this->synchronizer->setSearchFields('Vendor', ['industry']);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $this->dataAccess->create('Vendor', ['name' => 'Uno', 'industry' => 'Textiles'], $camila);
        $this->dataAccess->create('Vendor', ['name' => 'Dos', 'industry' => 'Minería'], $camila);

        $result = $this->dataAccess->list('Vendor', new QueryCriteria(search: 'Textiles'), $camila);

        self::assertSame(1, $result->total);
        self::assertSame('Uno', $result->rows[0]['name']);
    }

    // ------------------------------------------------------------------
    // Ancho explícito por columna en layout/list (pedido de Cristian, con
    // capturas: la cabecera y los datos del picker de registros
    // relacionados no quedaban alineados en columnas iguales, ni siendo
    // CSS grid - EspoCRM resuelve esto con un ancho en % o px por
    // columna). $widths es opcional y por nombre de campo - un campo sin
    // ancho reparte el espacio sobrante proporcionalmente, sin cambiar
    // nada del comportamiento de siempre.
    // ------------------------------------------------------------------

    public function test_set_list_columns_with_widths_is_reflected_in_layout(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'industry', 'industry', FieldType::String, nullable: true);

        $this->synchronizer->setListColumns('Vendor', ['industry', 'name'], ['industry' => '120px', 'name' => '20%']);

        $layout = $this->entities->get('Vendor')->layout;
        self::assertSame(['industry', 'name'], $layout->listFields);
        self::assertSame(['industry' => '120px', 'name' => '20%'], $layout->listColumnWidths);
    }

    public function test_set_list_columns_treats_a_missing_or_blank_width_as_no_explicit_width(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'industry', 'industry', FieldType::String, nullable: true);

        $this->synchronizer->setListColumns('Vendor', ['industry', 'name'], ['industry' => '120px', 'name' => '']);

        self::assertSame(['industry' => '120px'], $this->entities->get('Vendor')->layout->listColumnWidths, '"name" sin ancho (cadena vacía) no entra al mapa - reparto proporcional, no un ancho vacío');
    }

    public function test_set_list_columns_rejects_an_invalid_width_format(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setListColumns('Vendor', ['name'], ['name' => 'ancho-invalido']);
    }

    public function test_set_list_columns_rejects_a_width_for_a_field_not_in_columns(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'industry', 'industry', FieldType::String, nullable: true);

        $this->expectException(\LogicException::class);
        $this->synchronizer->setListColumns('Vendor', ['name'], ['industry' => '120px']);
    }

    public function test_set_list_columns_without_widths_keeps_the_default_empty_map(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->synchronizer->setListColumns('Vendor', ['name']);

        self::assertSame([], $this->entities->get('Vendor')->layout->listColumnWidths, 'sin tercer argumento, ningún campo queda con ancho explícito - mismo comportamiento que antes de este pedido');
    }

    // ------------------------------------------------------------------
    // B041 - Menú de Layout + dos configuraciones nuevas: smallList (tabla
    // compacta del hijo en la vista de un padre) y smallDetail (formulario
    // compacto del modal de crear/editar un hijo). Reusan
    // assertValidListColumns()/assertValidDetailLayout() sin cambios (ver
    // setSmallListColumns()/setSmallDetailLayout()), así que las pruebas
    // de validación son deliberadamente un espejo de las de arriba.
    // ------------------------------------------------------------------

    public function test_set_small_list_columns_rejects_an_unknown_field(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setSmallListColumns('Vendor', ['name', 'noExiste']);
    }

    public function test_set_small_list_columns_rejects_a_duplicate_field(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setSmallListColumns('Vendor', ['name', 'name']);
    }

    public function test_set_small_list_columns_is_reflected_in_entity_meta_and_clearing_it_restores_the_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'industry', 'industry', FieldType::String, nullable: true);

        self::assertSame(['name'], $this->entities->get('Vendor')->smallListFields, 'sin fila en xplaya_entity_small_list_layout, EntityMeta::DEFAULT_SMALL_FIELDS filtrado contra los campos reales - Vendor no tiene "description", solo "name" sobrevive el filtro');

        $this->synchronizer->setSmallListColumns('Vendor', ['industry', 'name']);

        self::assertSame(['industry', 'name'], $this->entities->get('Vendor')->smallListFields);

        $this->synchronizer->setSmallListColumns('Vendor', []);

        self::assertSame(['name'], $this->entities->get('Vendor')->smallListFields, 'un array vacío vuelve al default automático, no lo deja vacío');
    }

    // Mismo pedido de ancho explícito por columna que layout/list (ver la
    // sección de arriba) - assertValidColumnWidths()/columnsWithWidths()
    // son compartidos, así que un solo caso feliz y un solo rechazo
    // alcanzan acá (los demás casos de borde ya están cubiertos arriba).

    public function test_set_small_list_columns_with_widths_is_reflected_in_layout(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'industry', 'industry', FieldType::String, nullable: true);

        $this->synchronizer->setSmallListColumns('Vendor', ['industry', 'name'], ['industry' => '20%']);

        $layout = $this->entities->get('Vendor')->layout;
        self::assertSame(['industry', 'name'], $layout->smallListFields);
        self::assertSame(['industry' => '20%'], $layout->smallListColumnWidths);
        self::assertSame([], $layout->listColumnWidths, 'un ancho de layout/small-list no se mezcla con el de layout/list - son dos mapas independientes');
    }

    public function test_set_small_list_columns_rejects_an_invalid_width_format(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setSmallListColumns('Vendor', ['name'], ['name' => '120']);
    }

    // ------------------------------------------------------------------
    // B048 - default GLOBAL de mostrar/ocultar boton en layout/small-list
    // (dos flags nuevos en xplaya_entity_small_list_layout, junto a las
    // columnas de arriba) y su excepcion puntual por relacion,
    // setRelationButtonLayout() ("layout/relations", un apartado propio
    // de la entidad PADRE). Ver RelationDefinitionTest para la resolucion
    // final (excepcion puntual vs. default) en PHP puro, sin base.
    // ------------------------------------------------------------------

    public function test_set_small_list_columns_with_button_flags_is_reflected_in_layout(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        self::assertNull($this->entities->get('Vendor')->layout->smallListShowCreateButton, 'sin fila guardada, sin definir - se resuelve a mostrado donde se usa, no acá');
        self::assertNull($this->entities->get('Vendor')->layout->smallListShowAttachButton);

        $this->synchronizer->setSmallListColumns('Vendor', ['name'], [], showCreateButton: false, showAttachButton: true);

        $layout = $this->entities->get('Vendor')->layout;
        self::assertFalse($layout->smallListShowCreateButton);
        self::assertTrue($layout->smallListShowAttachButton);
    }

    public function test_set_relation_button_layout_rejects_an_ineligible_relation_name(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');
        $this->synchronizer->createRelation('Hijo', 'Padre', 'papa', 'hijos', 'papa_id');

        $this->expectException(\LogicException::class);
        // 'papa' es el lado BelongsTo (vive en Hijo, no en Padre) - nunca
        // aparece en el panel de registros relacionados de nadie, así que
        // no tiene ningún botón que configurar.
        $this->synchronizer->setRelationButtonLayout('Padre', [
            'papa' => ['showCreateButton' => null, 'showAttachButton' => null],
        ]);
    }

    public function test_set_relation_button_layout_rejects_an_incomplete_payload(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');
        $this->synchronizer->createEntity('Otro', 'otro');
        $this->synchronizer->createRelation('Hijo', 'Padre', 'papa', 'hijos', 'papa_id');
        $this->synchronizer->createRelation('Otro', 'Padre', 'papaOtro', 'otros', 'papa_otro_id');

        $this->expectException(\LogicException::class);
        // Falta 'otros' - la pantalla siempre manda su estado COMPLETO
        // (mismo criterio "todo o nada" que saveEnumValues(), B046).
        $this->synchronizer->setRelationButtonLayout('Padre', [
            'hijos' => ['showCreateButton' => false, 'showAttachButton' => null],
        ]);
    }

    public function test_set_relation_button_layout_is_reflected_in_entity_meta_relations(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');
        $this->synchronizer->createRelation('Hijo', 'Padre', 'papa', 'hijos', 'papa_id');

        $this->synchronizer->setRelationButtonLayout('Padre', [
            'hijos' => ['showCreateButton' => false, 'showAttachButton' => true],
        ]);

        $relation = $this->entities->get('Padre')->relation('hijos');
        self::assertNotNull($relation);
        self::assertFalse($relation->showCreateButton);
        self::assertTrue($relation->showAttachButton);
    }

    public function test_set_relation_button_layout_back_to_inherit_on_both_flags_clears_the_override(): void
    {
        $this->synchronizer->createEntity('Padre', 'padre');
        $this->synchronizer->createEntity('Hijo', 'hijo');
        $this->synchronizer->createRelation('Hijo', 'Padre', 'papa', 'hijos', 'papa_id');

        $this->synchronizer->setRelationButtonLayout('Padre', [
            'hijos' => ['showCreateButton' => false, 'showAttachButton' => false],
        ]);
        self::assertFalse($this->entities->get('Padre')->relation('hijos')->showCreateButton);

        // (null, null) en los dos botones de la misma relación vuelve a
        // "heredar" - PdoRelationButtonLayoutGateway::saveAll() borra la
        // fila en vez de guardar (null, null), así que esto también
        // ejercita ese camino de borrado.
        $this->synchronizer->setRelationButtonLayout('Padre', [
            'hijos' => ['showCreateButton' => null, 'showAttachButton' => null],
        ]);

        $relation = $this->entities->get('Padre')->relation('hijos');
        self::assertNull($relation->showCreateButton);
        self::assertNull($relation->showAttachButton);
    }

    public function test_set_relation_button_layout_rejects_an_unknown_parent_entity(): void
    {
        $this->expectException(\LogicException::class);
        $this->synchronizer->setRelationButtonLayout('NoExiste', []);
    }

    public function test_set_small_detail_layout_rejects_an_unknown_field(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\LogicException::class);
        $this->synchronizer->setSmallDetailLayout('Vendor', [
            ['cells' => [['type' => 'field', 'name' => 'noExiste', 'width' => 12]]],
        ]);
    }

    public function test_set_small_detail_layout_rejects_a_row_over_twelve_columns_wide(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'industry', 'industry', FieldType::String, nullable: true);

        $this->expectException(\LogicException::class);
        $this->synchronizer->setSmallDetailLayout('Vendor', [
            ['cells' => [
                ['type' => 'field', 'name' => 'name', 'width' => 8],
                ['type' => 'field', 'name' => 'industry', 'width' => 8],
            ]],
        ]);
    }

    public function test_set_small_detail_layout_is_reflected_in_entity_meta_and_clearing_it_restores_the_default(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'industry', 'industry', FieldType::String, nullable: true);

        $defaultRows = $this->entities->get('Vendor')->smallDetailLayout->rows;
        self::assertCount(1, $defaultRows, 'sin fila en xplaya_entity_small_detail_layout, el fallback automatico es un campo por fila - solo "name" sobrevive el filtro de EntityMeta::DEFAULT_SMALL_FIELDS');
        self::assertSame('name', $defaultRows[0]->cells[0]->name);

        $this->synchronizer->setSmallDetailLayout('Vendor', [
            ['cells' => [
                ['type' => 'field', 'name' => 'industry', 'width' => 6],
                ['type' => 'field', 'name' => 'name', 'width' => 6],
            ]],
        ]);

        $rows = $this->entities->get('Vendor')->smallDetailLayout->rows;
        self::assertCount(1, $rows);
        self::assertSame('industry', $rows[0]->cells[0]->name);
        self::assertSame('name', $rows[0]->cells[1]->name);

        $this->synchronizer->setSmallDetailLayout('Vendor', []);

        $resetRows = $this->entities->get('Vendor')->smallDetailLayout->rows;
        self::assertCount(1, $resetRows, 'un arbol vacio vuelve al default automatico, no lo deja vacio (a diferencia de setDetailLayout(), que si permite un arbol vacio explicito)');
        self::assertSame('name', $resetRows[0]->cells[0]->name);
    }

    // ------------------------------------------------------------------
    // B004 - Escritor de junction genérico para ManyToMany. A propósito
    // probado contra un par de entidades nuevo (Articulo/Etiqueta), nunca
    // contra Account/Contact - decisión explícita de Cristian de dejar esa
    // conversión tal cual quedó.
    // ------------------------------------------------------------------

    public function test_creating_a_many_to_many_relation_creates_a_verified_junction_table(): void
    {
        $this->synchronizer->createEntity('Articulo', 'articulo');
        $this->synchronizer->createEntity('Etiqueta', 'etiqueta');

        $this->synchronizer->createManyToManyRelation('Articulo', 'etiquetas', 'Etiqueta', 'articulos', 'articulo_etiqueta');

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_articulo_etiqueta'",
        );
        self::assertEqualsCanonicalizing(['id', 'articulo_id', 'etiqueta_id', 'deleted'], $columns);

        $articulo = $this->entities->get('Articulo');
        $etiqueta = $this->entities->get('Etiqueta');

        $etiquetasRelation = $articulo->relation('etiquetas');
        self::assertNotNull($etiquetasRelation);
        self::assertSame(RelationType::ManyToMany, $etiquetasRelation->type);
        self::assertSame('Etiqueta', $etiquetasRelation->targetEntity);
        self::assertTrue($etiquetasRelation->isManaged, 'B004: distingue esta relación de una hardcodeada como Task.teams');

        $articulosRelation = $etiqueta->relation('articulos');
        self::assertNotNull($articulosRelation);
        self::assertSame(RelationType::ManyToMany, $articulosRelation->type);
        self::assertSame('Articulo', $articulosRelation->targetEntity);
    }

    /**
     * B005: a diferencia de `createRelation()` (Uno a Muchos/Muchos a
     * Uno), una self-relation Muchos a Muchos SIGUE rechazada - no por el
     * guarda de self-relation (ya sacado), sino porque
     * `JunctionNaming::columnFor()` deriva el nombre de columna del
     * nombre de ENTIDAD, nunca del nombre de relación: las dos columnas
     * de la tabla puente de una self-relation siempre colisionan
     * ('articulo_id' y 'articulo_id'), y una tabla puente así no podría
     * distinguir un lado del otro. Documentado como pendiente en B005
     * - resolverlo requiere derivar las columnas por nombre de relación
     * y enseñarle a `relateViaJunction()`/`attachManyToMany()`/
     * `detachManyToMany()` a elegir la columna por relación, no por tipo
     * de entidad.
     */
    public function test_creating_a_many_to_many_self_relation_is_rejected_due_to_junction_column_collision(): void
    {
        $this->synchronizer->createEntity('Articulo', 'articulo');

        $this->expectException(\LogicException::class);
        $this->synchronizer->createManyToManyRelation('Articulo', 'relacionados', 'Articulo', 'relacionadosTambien', 'articulo_articulo');
    }

    /**
     * B005: los dos nombres de una self-relation no pueden coincidir -
     * los dos RelationDefinition que genera esta fila caen sobre la MISMA
     * entidad, así que compartir nombre los haría indistinguibles
     * (EntityMeta::relation() se quedaría con el primero, en silencio).
     */
    public function test_creating_a_many_to_many_self_relation_with_the_same_name_on_both_sides_is_rejected(): void
    {
        $this->synchronizer->createEntity('Articulo', 'articulo');

        $this->expectException(\LogicException::class);
        $this->synchronizer->createManyToManyRelation('Articulo', 'relacionados', 'Articulo', 'relacionados', 'articulo_articulo');
    }

    /**
     * B005: una segunda relación (con otro nombre) entre el mismo par ya
     * es válida - antes esto era la regla "una sola relación por par"
     * ("el caso simple primero"), sacada a propósito en esta ronda.
     */
    public function test_creating_a_second_many_to_many_relation_between_the_same_pair_is_allowed(): void
    {
        $this->synchronizer->createEntity('Articulo', 'articulo');
        $this->synchronizer->createEntity('Etiqueta', 'etiqueta');
        $this->synchronizer->createManyToManyRelation('Articulo', 'etiquetas', 'Etiqueta', 'articulos', 'articulo_etiqueta');

        $this->synchronizer->createManyToManyRelation('Etiqueta', 'otraVez', 'Articulo', 'otraVezTambien', 'otra_tabla');

        $etiqueta = $this->entities->get('Etiqueta');
        self::assertNotNull($etiqueta->relation('articulos'), 'la primera relación sigue viva');
        self::assertNotNull($etiqueta->relation('otraVez'), 'la segunda, entre el mismo par, también');
        self::assertNotNull($this->entities->get('Articulo')->relation('otraVezTambien'));
    }

    public function test_creating_a_many_to_many_relation_rejects_the_reserved_entity_team_table_name(): void
    {
        $this->synchronizer->createEntity('Articulo', 'articulo');
        $this->synchronizer->createEntity('Etiqueta', 'etiqueta');

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->createManyToManyRelation('Articulo', 'etiquetas', 'Etiqueta', 'articulos', 'entity_team');
    }

    public function test_creating_a_many_to_many_relation_rejects_a_name_collision(): void
    {
        $this->synchronizer->createEntity('Articulo', 'articulo');
        $this->synchronizer->createEntity('Etiqueta', 'etiqueta');

        // 'name' ya existe en Articulo - createEntity() lo provisiona por
        // defecto en toda entidad nueva.
        $this->expectException(\LogicException::class);
        $this->synchronizer->createManyToManyRelation('Articulo', 'name', 'Etiqueta', 'articulos', 'articulo_etiqueta');
    }

    public function test_attach_and_detach_link_and_unlink_through_the_generic_junction_writer(): void
    {
        $this->synchronizer->createEntity('Articulo', 'articulo');
        $this->synchronizer->createEntity('Etiqueta', 'etiqueta');
        $this->synchronizer->createManyToManyRelation('Articulo', 'etiquetas', 'Etiqueta', 'articulos', 'articulo_etiqueta');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $articuloId = $this->dataAccess->create('Articulo', ['name' => 'Camisa'], $camila);
        $etiquetaId = $this->dataAccess->create('Etiqueta', ['name' => 'Oferta'], $camila);

        $this->dataAccess->attachManyToMany('Articulo', $articuloId, 'etiquetas', $etiquetaId, $camila);

        $etiquetas = $this->dataAccess->relate('Articulo', $articuloId, 'etiquetas', new QueryCriteria(), $camila);
        self::assertCount(1, $etiquetas->rows);
        self::assertSame($etiquetaId, $etiquetas->rows[0]['id']);

        $articulos = $this->dataAccess->relate('Etiqueta', $etiquetaId, 'articulos', new QueryCriteria(), $camila);
        self::assertCount(1, $articulos->rows, 'la relación se lee igual desde el otro lado, sin escribir nada más');
        self::assertSame($articuloId, $articulos->rows[0]['id']);

        $this->dataAccess->detachManyToMany('Articulo', $articuloId, 'etiquetas', $etiquetaId, $camila);

        $etiquetasDespues = $this->dataAccess->relate('Articulo', $articuloId, 'etiquetas', new QueryCriteria(), $camila);
        self::assertCount(0, $etiquetasDespues->rows);
    }

    public function test_attaching_the_same_pair_twice_is_idempotent(): void
    {
        $this->synchronizer->createEntity('Articulo', 'articulo');
        $this->synchronizer->createEntity('Etiqueta', 'etiqueta');
        $this->synchronizer->createManyToManyRelation('Articulo', 'etiquetas', 'Etiqueta', 'articulos', 'articulo_etiqueta');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $articuloId = $this->dataAccess->create('Articulo', ['name' => 'Camisa'], $camila);
        $etiquetaId = $this->dataAccess->create('Etiqueta', ['name' => 'Oferta'], $camila);

        $this->dataAccess->attachManyToMany('Articulo', $articuloId, 'etiquetas', $etiquetaId, $camila);
        $this->dataAccess->attachManyToMany('Articulo', $articuloId, 'etiquetas', $etiquetaId, $camila);

        $count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM xplaya_articulo_etiqueta WHERE deleted = 0');
        self::assertSame(1, $count, 'un segundo attach del mismo par no debe duplicar la fila');
    }

    public function test_reattaching_after_a_detach_reuses_the_tombstoned_row(): void
    {
        // Mismo motivo que replaceTeams(): la unique key no incluye
        // `deleted`, así que un INSERT ciego después de un detach
        // colisionaría con la fila ya borrada lógicamente en vez de
        // reactivarla.
        $this->synchronizer->createEntity('Articulo', 'articulo');
        $this->synchronizer->createEntity('Etiqueta', 'etiqueta');
        $this->synchronizer->createManyToManyRelation('Articulo', 'etiquetas', 'Etiqueta', 'articulos', 'articulo_etiqueta');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $articuloId = $this->dataAccess->create('Articulo', ['name' => 'Camisa'], $camila);
        $etiquetaId = $this->dataAccess->create('Etiqueta', ['name' => 'Oferta'], $camila);

        $this->dataAccess->attachManyToMany('Articulo', $articuloId, 'etiquetas', $etiquetaId, $camila);
        $this->dataAccess->detachManyToMany('Articulo', $articuloId, 'etiquetas', $etiquetaId, $camila);
        $this->dataAccess->attachManyToMany('Articulo', $articuloId, 'etiquetas', $etiquetaId, $camila);

        $rows = $this->connection->fetchAllAssociative('SELECT deleted FROM xplaya_articulo_etiqueta');
        self::assertCount(1, $rows, 'una sola fila física para el par, nunca una nueva por cada attach/detach');
        self::assertSame(0, (int) $rows[0]['deleted']);
    }

    /**
     * Q2, el permiso aprobado: Editar sobre el origen. Un actor que solo
     * puede leer Articulo (y Etiqueta) no puede relacionarlos.
     */
    public function test_attach_requires_edit_on_the_source_record(): void
    {
        $this->synchronizer->createEntity('Articulo', 'articulo');
        $this->synchronizer->createEntity('Etiqueta', 'etiqueta');
        $this->synchronizer->createManyToManyRelation('Articulo', 'etiquetas', 'Etiqueta', 'articulos', 'articulo_etiqueta');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $articuloId = $this->dataAccess->create('Articulo', ['name' => 'Camisa'], $camila);
        $etiquetaId = $this->dataAccess->create('Etiqueta', ['name' => 'Oferta'], $camila);

        $this->connection->executeStatement("INSERT INTO xplaya_role (id, name, is_synthetic) VALUES ('role-solo-lectura', 'Solo lectura', 0)");
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level) VALUES
                ('role-solo-lectura', 'Articulo', 'read', 'all'),
                ('role-solo-lectura', 'Etiqueta', 'read', 'all')",
        );
        $lector = new UserContext('user-lector', ['role-solo-lectura'], [], UserType::Regular);

        $this->expectException(AccessDeniedException::class);
        $this->dataAccess->attachManyToMany('Articulo', $articuloId, 'etiquetas', $etiquetaId, $lector);
    }

    /**
     * Q2, la otra mitad: sobre el destino alcanza con Leer - Editar ahí no
     * hace falta, porque ningún campo del destino se modifica.
     */
    public function test_attach_only_requires_read_not_edit_on_the_target_record(): void
    {
        $this->synchronizer->createEntity('Articulo', 'articulo');
        $this->synchronizer->createEntity('Etiqueta', 'etiqueta');
        $this->synchronizer->createManyToManyRelation('Articulo', 'etiquetas', 'Etiqueta', 'articulos', 'articulo_etiqueta');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $articuloId = $this->dataAccess->create('Articulo', ['name' => 'Camisa'], $camila);
        $etiquetaId = $this->dataAccess->create('Etiqueta', ['name' => 'Oferta'], $camila);

        $this->connection->executeStatement("INSERT INTO xplaya_role (id, name, is_synthetic) VALUES ('role-editor-articulo', 'Editor de artículo', 0)");
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level) VALUES
                ('role-editor-articulo', 'Articulo', 'read', 'all'),
                ('role-editor-articulo', 'Articulo', 'edit', 'all'),
                ('role-editor-articulo', 'Etiqueta', 'read', 'all')",
        );
        $editor = new UserContext('user-editor', ['role-editor-articulo'], [], UserType::Regular);

        $this->dataAccess->attachManyToMany('Articulo', $articuloId, 'etiquetas', $etiquetaId, $editor);

        $etiquetas = $this->dataAccess->relate('Articulo', $articuloId, 'etiquetas', new QueryCriteria(), $camila);
        self::assertCount(1, $etiquetas->rows, 'attach exitoso sin permiso de Editar sobre el destino - solo Leer alcanza');
    }

    /**
     * RelationDefinition::$isManaged es la única puerta - una relación
     * ManyToMany hardcodeada (Task.teams) nunca llega a este mecanismo
     * genérico, tenga o no permiso el actor.
     */
    public function test_attach_rejects_a_hardcoded_many_to_many_relation(): void
    {
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $this->expectException(\InvalidArgumentException::class);
        $this->dataAccess->attachManyToMany('Task', 'task-followup', 'teams', 'team-anything', $camila);
    }

    /**
     * B032: pedido en vivo de Cristian - sacar la opción "Al crear" de la
     * pantalla de fórmulas (antes había un script por evento,
     * setEntityFormulas($entityName, $formulaOnCreate, $formulaOnUpdate))
     * y que el único script que queda corra siempre, en create() y en
     * update() por igual, sin tener que duplicarlo en dos cajas. Este test
     * es la prueba directa de ese pedido: UN solo setEntityFormula(),
     * evaluado en los dos eventos sobre el mismo campo derivado.
     */
    public function test_a_single_formula_runs_on_both_create_and_update(): void
    {
        $this->synchronizer->setEntityFormula('Account', "description: 'Cuenta: ' ~ name");

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Account', ['name' => 'Acme'], $camila);
        self::assertSame(
            'Cuenta: Acme',
            (string) $this->connection->fetchOne('SELECT description FROM xplaya_account WHERE id = ?', [$id]),
            'la fórmula corre en create() aunque nunca hubo un script "al crear" separado',
        );

        $this->dataAccess->update('Account', $id, ['name' => 'Acme Corp'], $camila);
        self::assertSame(
            'Cuenta: Acme Corp',
            (string) $this->connection->fetchOne('SELECT description FROM xplaya_account WHERE id = ?', [$id]),
            'el MISMO script vuelve a correr en update(), sin configurarlo aparte',
        );
    }

    public function test_set_entity_formula_can_be_cleared(): void
    {
        $this->synchronizer->setEntityFormula('Account', "description: 'Cuenta: ' ~ name");
        $this->synchronizer->setEntityFormula('Account', null);

        self::assertNull($this->entities->get('Account')->formula);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Account', ['name' => 'Acme', 'description' => 'a mano'], $camila);
        self::assertSame('a mano', (string) $this->connection->fetchOne('SELECT description FROM xplaya_account WHERE id = ?', [$id]));
    }

    public function test_set_entity_formula_rejects_an_invalid_script_without_persisting_anything(): void
    {
        try {
            $this->synchronizer->setEntityFormula('Account', 'noExiste: 1 + 1');
            self::fail('se esperaba FormulaException para un campo que no existe');
        } catch (FormulaException) {
            // esperado
        }

        self::assertNull($this->entities->get('Account')->formula, 'un script inválido no debe persistir nada');
    }

    /**
     * B033: la acción masiva "Ejecutar fórmula" (EntityBulkRunFormulaPageController)
     * llama a update($type, $id, [], $actor) - SIN ningún cambio real -
     * para recalcular los campos derivados de un registro ya existente.
     * Este test prueba exactamente ese mecanismo, con el caso real que lo
     * motiva: una fórmula configurada DESPUÉS de crear el registro ("ya
     * tengo datos cargados, ahora quiero aplicarles la fórmula nueva") no
     * toca esos registros solos - recién se aplica cuando alguien llama
     * update() sobre ellos, aunque sea sin cambiar nada más.
     */
    public function test_an_empty_update_recomputes_a_formula_added_after_the_record_existed(): void
    {
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Account', ['name' => 'Acme'], $camila);

        self::assertNull(
            $this->connection->fetchOne('SELECT description FROM xplaya_account WHERE id = ?', [$id]),
            'sin fórmula configurada todavía, description queda como vino (null)',
        );

        $this->synchronizer->setEntityFormula('Account', "description: 'Cuenta: ' ~ name");

        $this->dataAccess->update('Account', $id, [], $camila);

        self::assertSame(
            'Cuenta: Acme',
            (string) $this->connection->fetchOne('SELECT description FROM xplaya_account WHERE id = ?', [$id]),
            'update() con $changes vacío igual recalcula la fórmula sobre la fila existente',
        );
    }

    /**
     * B033: mismo criterio de lote que
     * DataAccessTest::test_deleting_multiple_ids_continues_past_a_denied_one_instead_of_stopping()
     * ya prueba para el borrado masivo (B031) - EntityBulkRunFormulaPageController
     * recorre los ids uno por uno, atrapa AccessException de cada uno por
     * separado y sigue con el resto del lote. Reproducido acá con el
     * mismo bucle porque este proyecto no tiene tests de controlador (ver
     * el docblock de la clase) - lo que hace falta probar es que
     * DataAccess::update() sigue evaluando permiso FILA POR FILA dentro
     * de un lote, no una sola vez para todo el lote.
     */
    public function test_running_a_formula_on_multiple_ids_continues_past_a_denied_one(): void
    {
        $rocio = new UserContext('user-rocio', ['role-sales-rep', 'role-acct-mgr'], ['team-sales', 'team-actmgmt'], UserType::Regular);
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $ownTeamId = $this->dataAccess->create('Account', ['name' => 'Del equipo de rocio'], $rocio);
        $otherTeamId = $this->dataAccess->create(
            'Account',
            ['name' => 'De otro equipo', 'teams' => ['team-finance']],
            $camila,
        );

        // La fórmula se define DESPUÉS de crear los registros: corre también
        // al crear, y si estuviera antes ambos nacerían ya calculados y el
        // test no distinguiría qué hizo la ejecución en lote.
        $this->synchronizer->setEntityFormula('Account', "description: 'Cuenta: ' ~ name");

        $updated = 0;
        $failed = 0;
        foreach ([$ownTeamId, $otherTeamId] as $id) {
            try {
                $this->dataAccess->update('Account', $id, [], $rocio);
                ++$updated;
            } catch (AccessDeniedException) {
                ++$failed;
            }
        }

        self::assertSame(1, $updated);
        self::assertSame(1, $failed);
        self::assertSame(
            'Cuenta: Del equipo de rocio',
            (string) $this->connection->fetchOne('SELECT description FROM xplaya_account WHERE id = ?', [$ownTeamId]),
        );
        self::assertNull($this->connection->fetchOne('SELECT description FROM xplaya_account WHERE id = ?', [$otherTeamId]));
    }

    // ------------------------------------------------------------------
    // B036 - "Campo tipo Moneda": SchemaSynchronizer::addCurrencyField()
    // provisiona 3 campos comunes (monto Decimal, {base}MonedaId Enum con
    // fuente 'Moneda', {base}Convertido Decimal $computed) y una linea de
    // formula, en vez de un FieldType nuevo. Ver el docblock del metodo
    // para el analisis completo.
    // ------------------------------------------------------------------

    public function test_add_currency_field_provisions_three_fields_and_a_computed_formula(): void
    {
        $this->synchronizer->createEntity('Factura', 'factura');
        $this->synchronizer->addCurrencyField('Factura', 'monto', 'monto');

        $meta = $this->entities->get('Factura');

        $monto = $meta->fieldByLogicalName('monto');
        self::assertNotNull($monto);
        self::assertSame(FieldType::Decimal, $monto->type);
        self::assertFalse($monto->readOnly);

        $monedaId = $meta->fieldByLogicalName('montoMonedaId');
        self::assertNotNull($monedaId, 'el selector de moneda se deriva del nombre base');
        self::assertSame(FieldType::Enum, $monedaId->type);
        self::assertSame('Moneda', $monedaId->enumSourceEntity, 'B034: fuente en vivo, no catalogo estatico');
        self::assertFalse($monedaId->readOnly);

        $convertido = $meta->fieldByLogicalName('montoConvertido');
        self::assertNotNull($convertido, 'el calculado tambien se deriva del nombre base');
        self::assertSame(FieldType::Decimal, $convertido->type);
        self::assertTrue($convertido->readOnly, 'el tercer campo del bundle nace de solo lectura');

        self::assertNull($meta->formula, 'el calculo vive en el campo, no en el script de la entidad');
        self::assertSame(
            "related(\"montoMonedaId\") ? monto * related(\"montoMonedaId\")['tasaConversion'] : monto",
            $convertido->defaultExpression,
        );
    }

    /**
     * Tarea A (Cristian, verbatim): "en el caso de CAMPOMonedaId, usar
     * siempre el label 'Moneda'" - sin importar el $label que el
     * administrador haya dado para el MONTO, el selector nace con esta
     * etiqueta fija (setLabel() incondicional en addCurrencyField(), ver
     * su docblock).
     */
    public function test_add_currency_field_always_labels_the_currency_picker_moneda(): void
    {
        $this->synchronizer->createEntity('Factura', 'factura');
        $this->synchronizer->addCurrencyField('Factura', 'monto', 'monto', label: 'Monto de la factura');

        $row = $this->connection->fetchAssociative(
            "SELECT label, deleted FROM xplaya_label WHERE label_key = 'Factura.montoMonedaId' AND locale = 'es_ES'",
        );
        self::assertNotFalse($row);
        self::assertSame('Moneda', $row['label']);
        self::assertSame(0, (int) $row['deleted']);
    }

    /**
     * El ejemplo exacto que dio Cristian al pedir la funcionalidad: 2 USD a
     * una tasa de 1000 se guardan como 2000; si despues se cambia la
     * moneda del registro a la moneda base (CLP, tasa 1), la conversion
     * respeta la tasa - nunca reinterpreta el monto ya guardado - y da 2,
     * no 2000 ni ningun otro numero "reescalado".
     */
    public function test_add_currency_field_recomputes_conversion_when_the_records_currency_changes(): void
    {
        $this->synchronizer->createEntity('Factura', 'factura');
        $this->synchronizer->addCurrencyField('Factura', 'monto', 'monto');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $usdId = $this->dataAccess->create('Moneda', ['name' => 'Dolar', 'codigo' => 'USD', 'tasaConversion' => '1000.00'], $camila);

        $facturaId = $this->dataAccess->create('Factura', ['monto' => '2', 'montoMonedaId' => $usdId], $camila);
        self::assertSame(
            '2000.00',
            (string) $this->connection->fetchOne('SELECT monto_convertido FROM xplaya_factura WHERE id = ?', [$facturaId]),
        );

        // 'moneda-clp' (tasa 1.00) ya viene sembrada en seed_demo.sql - es
        // la moneda base del sistema (xplaya_system_setting).
        $this->dataAccess->update('Factura', $facturaId, ['montoMonedaId' => 'moneda-clp'], $camila);
        self::assertSame(
            '2.00',
            (string) $this->connection->fetchOne('SELECT monto_convertido FROM xplaya_factura WHERE id = ?', [$facturaId]),
            'la tasa de la NUEVA moneda se aplica al mismo monto guardado (2), nunca se reescala el monto',
        );
    }

    /**
     * Regresion directa del bug encontrado al verificar esta
     * implementacion contra el parser/evaluator reales de
     * Symfony\Component\ExpressionLanguage: sin el guard `related(...) ?
     * ... : null` que antepone la formula generada, guardar un registro
     * ANTES de elegir moneda (el selector queda vacio a proposito - esta
     * version no autocompleta la moneda base, ver el docblock de
     * addCurrencyField()) revienta con RuntimeException en cuanto la
     * formula intenta indexar el resultado null de related(). Este test
     * prueba que el guard sigue en su lugar: guardar sin moneda no debe
     * tirar nada, y el calculado debe quedar en null, no en 0 ni en un
     * error.
     */
    public function test_add_currency_field_saves_cleanly_without_throwing_when_no_currency_is_selected_yet(): void
    {
        $this->synchronizer->createEntity('Factura', 'factura');
        $this->synchronizer->addCurrencyField('Factura', 'monto', 'monto');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $facturaId = $this->dataAccess->create('Factura', ['monto' => '2'], $camila);

        self::assertSame(
            '2.00',
            (string) $this->connection->fetchOne('SELECT monto_convertido FROM xplaya_factura WHERE id = ?', [$facturaId]),
            'sin moneda seleccionada el monto ya esta en la moneda base: se copia tal cual, y nunca revienta el guardado',
        );
    }

    /**
     * Bug reportado por Cristian, verbatim, tras usar la funcionalidad en
     * vivo: "Al intentar crear un registro de la entidad SimulacionCredito
     * y el campo gastoAdministrativo no está en el layout, aparece el
     * error: Variable 'gastoAdministrativo' is not valid... Este campo no
     * es obligatorio, por lo que no debería dar este error si no está en
     * el layout." Distinto del test de arriba: ahí 'monto' SÍ viaja en
     * $data (con valor '2'), solo falta la moneda - acá 'monto' NO viaja
     * en $data en absoluto, exactamente lo que pasa cuando un campo
     * opcional queda afuera del layout de alta (EntityFormFields nunca
     * pone un <input> para él, así que el navegador nunca lo manda).
     * Root cause: DataAccess::logicalRecordFrom() solo agregaba una clave
     * al $record que ve la fórmula cuando la columna física ya estaba
     * presente en $columns - un campo ausente del todo en create()
     * (a diferencia de update(), donde $recordSource siempre trae la fila
     * completa) hacía que Symfony\ExpressionLanguage viera una variable
     * sin definir y reventara, en vez de tratarla como null. Corregido:
     * ver el docblock de logicalRecordFrom().
     */
    public function test_add_currency_field_saves_cleanly_when_the_amount_field_itself_is_absent_from_the_payload(): void
    {
        $this->synchronizer->createEntity('Factura', 'factura');
        $this->synchronizer->addCurrencyField('Factura', 'monto', 'monto');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        // Ni 'monto' ni 'montoMonedaId' viajan - el equivalente exacto de
        // que ambos campos queden afuera del layout de alta.
        $facturaId = $this->dataAccess->create('Factura', [], $camila);

        self::assertNull(
            $this->connection->fetchOne('SELECT monto_convertido FROM xplaya_factura WHERE id = ?', [$facturaId]),
            'con el campo monto totalmente ausente del payload (no solo vacío), el calculado queda en null - nunca revienta el guardado',
        );
    }

    /**
     * "Requerido"/"Datos personales" aplican SOLO al monto - decision
     * explicita documentada en el docblock de addCurrencyField(): no
     * tendria sentido pedir el selector de moneda o el calculado
     * "requeridos" por separado.
     */
    public function test_add_currency_field_applies_required_only_to_the_base_amount_field(): void
    {
        $this->synchronizer->createEntity('Factura', 'factura');
        $this->synchronizer->addCurrencyField('Factura', 'monto', 'monto', required: true, requiredDefault: '0');

        $meta = $this->entities->get('Factura');
        self::assertTrue($meta->fieldByLogicalName('monto')->required);
        self::assertSame('0', $meta->fieldByLogicalName('monto')->requiredDefault, 'el valor de respaldo tiene que sobrevivir el mismo camino que "required" - antes solo se probaba required, no requiredDefault');
        self::assertFalse($meta->fieldByLogicalName('montoMonedaId')->required);
        self::assertFalse($meta->fieldByLogicalName('montoConvertido')->required);
    }

    /**
     * Cristian reportó en vivo, tras probar "Agregar campo" > "Moneda" con
     * "Requerido" + "Valor por defecto" tildados, que el valor no quedaba
     * guardado. Con "Requerido" tildado (como acá) el camino ya
     * funcionaba - este test lo confirma end-to-end contra
     * DataAccess::create() (mismo patrón que
     * test_create_autofills_a_missing_required_field_with_its_business_default).
     * El bug real, encontrado después con un reporte más preciso de
     * Cristian (campo valorCuota, default 10000, SIN marcar "Requerido"),
     * era otro: ver test_add_currency_field_saves_the_business_default_even_when_not_marked_required()
     * de abajo.
     */
    public function test_add_currency_field_autofills_the_amount_with_its_business_default_when_created_empty(): void
    {
        $this->synchronizer->createEntity('Factura', 'factura');
        $this->synchronizer->addCurrencyField('Factura', 'monto', 'monto', required: true, requiredDefault: '0');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Factura', [], $camila);

        $factura = $this->dataAccess->find('Factura', $id, $camila);
        // La columna es DECIMAL: la base devuelve '0.00', no '0'. Se compara el
        // valor, no la escala.
        self::assertNotNull($factura['monto'], 'sin dato, el monto se completa con el valor de respaldo configurado - nunca en silencio con NULL');
        self::assertEqualsWithDelta(0.0, (float) $factura['monto'], 0.00001);
    }

    /**
     * El bug real: Cristian reportó "creé el campo valorCuota con valor
     * por defecto 10000, el cual no se guardó" - esta vez SIN marcar
     * "Requerido". addCurrencyField() envolvía la llamada a
     * setFieldRequired() en `if ($required) { ... }`, así que con
     * "Requerido" sin marcar la llamada entera se saltaba entera y
     * requiredDefault nunca llegaba a
     * SchemaGateway::updateFieldRequired()/la base de datos - sin ningún
     * aviso. A diferencia de un campo común
     * (SchemaAddFieldPageController::__invoke(), rama no-'currency'), que
     * siempre llama a setFieldRequired() sin ningún condicional.
     * Corregido quitando el `if` - ver addCurrencyField().
     */
    public function test_add_currency_field_saves_the_business_default_even_when_not_marked_required(): void
    {
        $this->synchronizer->createEntity('SimulacionCredito', 'simulacion_credito');
        $this->synchronizer->addCurrencyField('SimulacionCredito', 'valorCuota', 'valor_cuota', required: false, requiredDefault: '10000');

        $meta = $this->entities->get('SimulacionCredito');
        self::assertFalse($meta->fieldByLogicalName('valorCuota')->required);
        self::assertSame('10000', $meta->fieldByLogicalName('valorCuota')->requiredDefault, 'un valor de respaldo cargado sin marcar "Requerido" tiene que sobrevivir igual - antes se perdia por completo, porque el `if ($required)` envolvia toda la llamada a setFieldRequired()');
    }

    /**
     * Access\FieldSecurity::editableFields() es quien hace cumplir
     * $computed - probado acá contra el motor real (DataAccess::create()),
     * no contra FieldSecurity aislado: un payload que intenta poner
     * montoConvertido a mano se rechaza entero, igual que cualquier otro
     * campo fuera de lo editable (Access\RowMapper::toColumns() "todo o
     * nada").
     */
    public function test_add_currency_field_rejects_a_direct_write_to_the_computed_field(): void
    {
        $this->synchronizer->createEntity('Factura', 'factura');
        $this->synchronizer->addCurrencyField('Factura', 'monto', 'monto');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $this->expectException(\Xplaya\Core\Access\Exception\FieldNotAllowedException::class);
        $this->dataAccess->create('Factura', ['monto' => '2', 'montoConvertido' => '999999'], $camila);
    }

    /**
     * setEntityFormula() ya validado/persistido antes de addCurrencyField()
     * nunca se pisa - la nueva linea se AGREGA, misma decision que el
     * docblock de addCurrencyField() documenta.
     */
    public function test_add_currency_field_merges_with_a_preexisting_formula_instead_of_replacing_it(): void
    {
        $this->synchronizer->createEntity('Factura', 'factura');
        $this->synchronizer->addField('Factura', 'folio', 'folio', FieldType::Int, nullable: true);
        $this->synchronizer->setEntityFormula('Factura', 'folio: 1');

        $this->synchronizer->addCurrencyField('Factura', 'monto', 'monto');

        $formula = $this->entities->get('Factura')->formula;
        self::assertSame('folio: 1', $formula, 'la linea preexistente sigue ahi, sin lineas nuevas');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $facturaId = $this->dataAccess->create('Factura', ['monto' => '2', 'montoMonedaId' => 'moneda-clp'], $camila);

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT folio FROM xplaya_factura WHERE id = ?', [$facturaId]));
        self::assertSame('2.00', (string) $this->connection->fetchOne('SELECT monto_convertido FROM xplaya_factura WHERE id = ?', [$facturaId]));
    }

    /**
     * B035: linkTemplate solo tiene sentido cuando format === Link (ver el
     * docblock de addField()) - pedirla para cualquier otro formato,
     * incluido "sin formato", se rechaza antes de tocar la base.
     */
    public function test_a_link_template_without_link_format_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->addField('Vendor', 'site', 'site', FieldType::String, nullable: true, linkTemplate: LinkTemplate::Url);
    }

    /**
     * B035: a diferencia del resto de FieldFormat, un Link NUEVO exige
     * elegir una plantilla - no hay forma de saber cómo armar el link
     * clickeable sin ella.
     */
    public function test_a_link_field_without_a_template_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->addField('Vendor', 'site', 'site', FieldType::String, nullable: true, format: FieldFormat::Link);
    }

    public function test_a_validation_pattern_is_rejected_on_a_field_type_other_than_string_or_text(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        try {
            $this->synchronizer->addField('Vendor', 'age', 'age', FieldType::Int, nullable: true, validationPattern: '^\d+$');
            self::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertNotContains('age', $columns, 'the rejected field must never reach the database');
    }

    /**
     * addField() compila el patrón antes de guardarlo (con '#'.$pattern.'#u',
     * igual que Access\RowMapper::assertPattern() al usarlo después) para no
     * descubrir un patrón roto recién en el primer guardado de un registro.
     */
    public function test_an_invalid_regex_pattern_is_rejected_before_touching_the_database(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        try {
            $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, validationPattern: '[unclosed');
            self::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertNotContains('code', $columns, 'the rejected field must never reach the database');
    }

    public function test_a_validation_pattern_longer_than_255_characters_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, validationPattern: str_repeat('a', 256));
    }

    /**
     * B035: `format` sigue guardándose como 'url' en la base (mismo valor de
     * storage que el viejo caso "Web", cero migración de datos) - lo único
     * nuevo es `link_template`, en su propia columna.
     */
    public function test_a_link_field_with_a_template_persists_and_round_trips(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'whatsapp', 'whatsapp', FieldType::String, nullable: true, format: FieldFormat::Link, linkTemplate: LinkTemplate::Whatsapp);

        $row = $this->connection->fetchAssociative(
            "SELECT format, link_template FROM xplaya_field_definition WHERE column_name = 'whatsapp'",
        );
        self::assertNotFalse($row);
        self::assertSame('url', $row['format'], 'B035: el valor de storage de Link sigue siendo "url", sin migracion de datos');
        self::assertSame('whatsapp', $row['link_template']);

        $field = $this->entities->get('Vendor')->fieldByLogicalName('whatsapp');
        self::assertNotNull($field);
        self::assertSame(FieldFormat::Link, $field->format);
        self::assertSame(LinkTemplate::Whatsapp, $field->linkTemplate);
    }

    public function test_a_validation_pattern_persists_and_round_trips(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, validationPattern: '^[A-Z]{2}\d{6}$');

        $row = $this->connection->fetchAssociative(
            "SELECT f.validation_pattern FROM xplaya_field_definition f JOIN xplaya_entity_definition e ON e.id = f.entity_definition_id WHERE e.name = 'Vendor' AND f.column_name = 'code'",
        );
        self::assertNotFalse($row);
        self::assertSame('^[A-Z]{2}\d{6}$', $row['validation_pattern']);

        $field = $this->entities->get('Vendor')->fieldByLogicalName('code');
        self::assertNotNull($field);
        self::assertSame('^[A-Z]{2}\d{6}$', $field->validationPattern);
    }

    public function test_the_validation_pattern_can_be_changed_and_removed_after_the_field_exists(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true);
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $this->synchronizer->setFieldValidationPattern('Vendor', 'code', '^\d{7,8}-[\dkK]$');
        self::assertSame('^\d{7,8}-[\dkK]$', $this->entities->get('Vendor')->fieldByLogicalName('code')?->validationPattern);

        try {
            $this->dataAccess->create('Vendor', ['code' => 'no-es-un-rut'], $camila);
            self::fail('Se esperaba InvalidFieldPatternException.');
        } catch (\Xplaya\Core\Access\Exception\InvalidFieldPatternException) {
            // esperado
        }
        $this->dataAccess->create('Vendor', ['code' => '12345678-k'], $camila);

        $this->synchronizer->setFieldValidationPattern('Vendor', 'code', '');
        self::assertNull($this->entities->get('Vendor')->fieldByLogicalName('code')?->validationPattern);
        $this->dataAccess->create('Vendor', ['code' => 'ya-no-se-valida'], $camila);
    }

    public function test_an_invalid_validation_pattern_is_rejected_when_editing(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, validationPattern: '^a$');

        try {
            $this->synchronizer->setFieldValidationPattern('Vendor', 'code', '[unclosed');
            self::fail('Se esperaba InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
            self::assertSame('^a$', $this->entities->get('Vendor')->fieldByLogicalName('code')?->validationPattern, 'un patrón inválido no pisa el anterior');
        }
    }

    public function test_a_validation_pattern_cannot_be_set_on_a_non_text_field_when_editing(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'age', 'age', FieldType::Int, nullable: true);

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->setFieldValidationPattern('Vendor', 'age', '^\d+$');
    }

    /**
     * El punto de todo lo anterior: el rechazo llega también por el camino
     * real de guardado (DataAccess::create() -> Access\RowMapper::
     * toColumns()), no solo cuando se llama a addField().
     */
    public function test_a_link_field_with_a_template_is_enforced_through_the_real_create_path(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'site', 'site', FieldType::String, nullable: true, format: FieldFormat::Link, linkTemplate: LinkTemplate::Url);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $this->expectException(\Xplaya\Core\Access\Exception\InvalidFieldFormatException::class);
        $this->dataAccess->create('Vendor', ['site' => 'no-tiene-esquema'], $camila);
    }

    public function test_a_validation_pattern_is_enforced_through_the_real_create_path(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, validationPattern: '^[A-Z]{2}\d{6}$');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $this->expectException(\Xplaya\Core\Access\Exception\InvalidFieldPatternException::class);
        $this->dataAccess->create('Vendor', ['code' => 'invalido'], $camila);
    }

    /**
     * B044: a diferencia de $format/$linkTemplate/$validationPattern, el
     * texto de ayuda no tiene ninguna restriccion de FieldType - tiene
     * sentido en cualquier campo, no solo texto.
     */
    public function test_a_help_text_applies_to_any_field_type_not_only_string_or_text(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'isActive', 'is_active', FieldType::Bool, nullable: true, helpText: 'Marca si el proveedor sigue operando.');

        $field = $this->entities->get('Vendor')->fieldByLogicalName('isActive');
        self::assertNotNull($field);
        self::assertSame('Marca si el proveedor sigue operando.', $field->helpText);
    }

    public function test_a_help_text_persists_and_round_trips(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, helpText: 'Codigo interno, sin espacios.');

        $row = $this->connection->fetchAssociative(
            "SELECT f.help_text FROM xplaya_field_definition f JOIN xplaya_entity_definition e ON e.id = f.entity_definition_id WHERE e.name = 'Vendor' AND f.column_name = 'code'",
        );
        self::assertNotFalse($row);
        self::assertSame('Codigo interno, sin espacios.', $row['help_text']);

        $field = $this->entities->get('Vendor')->fieldByLogicalName('code');
        self::assertNotNull($field);
        self::assertSame('Codigo interno, sin espacios.', $field->helpText);
    }

    /**
     * Un campo sin texto de ayuda (el caso normal, la inmensa mayoria) sigue
     * naciendo con help_text NULL - mismo criterio que format/link_template/
     * validation_pattern cuando no se piden.
     */
    public function test_a_field_without_help_text_stays_null(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true);

        $field = $this->entities->get('Vendor')->fieldByLogicalName('code');
        self::assertNotNull($field);
        self::assertNull($field->helpText);
    }

    public function test_a_help_text_longer_than_500_characters_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        try {
            $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, helpText: str_repeat('a', 501));
            self::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertNotContains('code', $columns, 'the rejected field must never reach the database');
    }

    /**
     * A diferencia de $linkTemplate (regla 11, congelado para siempre), el
     * texto de ayuda es metadata cosmetica pura - SI se
     * puede cambiar despues de creado el campo, via editField().
     */
    public function test_editing_a_field_updates_its_help_text(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, helpText: 'Version vieja del texto.');

        $this->synchronizer->editField('Vendor', 'code', newDefaultValue: null, isPersonalData: false, relaxToNullable: false, helpText: 'Version nueva del texto.');

        $row = $this->connection->fetchAssociative(
            "SELECT f.help_text FROM xplaya_field_definition f JOIN xplaya_entity_definition e ON e.id = f.entity_definition_id WHERE e.name = 'Vendor' AND f.column_name = 'code'",
        );
        self::assertNotFalse($row);
        self::assertSame('Version nueva del texto.', $row['help_text']);

        $field = $this->entities->get('Vendor')->fieldByLogicalName('code');
        self::assertNotNull($field);
        self::assertSame('Version nueva del texto.', $field->helpText);
    }

    /**
     * editField() no recibe un helpText explicito -> vuelve a NULL, mismo
     * criterio "el formulario siempre manda el estado completo" que ya usan
     * $isPersonalData/$required en este mismo metodo (nunca un patch
     * parcial).
     */
    public function test_editing_a_field_without_passing_help_text_clears_it(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, helpText: 'Texto que va a desaparecer.');

        $this->synchronizer->editField('Vendor', 'code', newDefaultValue: null, isPersonalData: false, relaxToNullable: false);

        $field = $this->entities->get('Vendor')->fieldByLogicalName('code');
        self::assertNotNull($field);
        self::assertNull($field->helpText);
    }

    public function test_edit_field_help_text_longer_than_500_characters_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true);

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->editField('Vendor', 'code', newDefaultValue: null, isPersonalData: false, relaxToNullable: false, helpText: str_repeat('a', 501));
    }

    /**
     * B045: a diferencia de DateTime (DATETIME), un campo "Fecha" corre su
     * propio ALTER TABLE con columna DATE - verificado directo contra
     * information_schema, mismo criterio que el resto de esta clase.
     */
    public function test_a_date_field_creates_a_real_date_column(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'foundedOn', 'founded_on', FieldType::Date, nullable: true);

        $row = $this->connection->fetchAssociative(
            "SELECT DATA_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'founded_on'",
        );
        self::assertNotFalse($row);
        self::assertSame('date', $row['DATA_TYPE']);
    }

    /** Mismo chequeo que el de arriba, para "Hora" (TIME). */
    public function test_a_time_field_creates_a_real_time_column(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'opensAt', 'opens_at', FieldType::Time, nullable: true);

        $row = $this->connection->fetchAssociative(
            "SELECT DATA_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'opens_at'",
        );
        self::assertNotFalse($row);
        self::assertSame('time', $row['DATA_TYPE']);
    }

    /**
     * Sin elegir precision explicita, un campo Date nace "Fecha completa" -
     * nunca rechazado por faltar, a diferencia de $linkTemplate en un Link
     * nuevo (B035).
     */
    public function test_a_date_field_defaults_to_full_precision_when_not_specified(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'foundedOn', 'founded_on', FieldType::Date, nullable: true);

        $field = $this->entities->get('Vendor')->fieldByLogicalName('foundedOn');
        self::assertNotNull($field);
        self::assertSame(DatePrecision::Full, $field->datePrecision);
    }

    public function test_a_date_field_with_month_year_precision_persists_and_round_trips(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'cardExpiry', 'card_expiry', FieldType::Date, nullable: true, datePrecision: DatePrecision::MonthYear);

        $row = $this->connection->fetchAssociative(
            "SELECT date_precision FROM xplaya_field_definition WHERE column_name = 'card_expiry'",
        );
        self::assertNotFalse($row);
        self::assertSame('month', $row['date_precision']);

        $field = $this->entities->get('Vendor')->fieldByLogicalName('cardExpiry');
        self::assertNotNull($field);
        self::assertSame(DatePrecision::MonthYear, $field->datePrecision);
    }

    /**
     * $datePrecision es ortogonal a FieldType solo en el sentido inverso
     * que $format/$linkTemplate - acá lo que se rechaza es pasarla en un
     * campo que NO es Date.
     */
    public function test_date_precision_is_rejected_for_a_non_date_field(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, datePrecision: DatePrecision::Full);
    }

    /**
     * El punto de todo lo anterior: un campo Date participa del guardado
     * real (DataAccess::create()) con el mismo formato que MySQL/MariaDB
     * espera para una columna DATE ('YYYY-MM-DD') - Access\RowMapper no le
     * aplica ninguna validacion de forma propia (a diferencia de
     * $format/$validationPattern), asi que cualquier string llega tal cual
     * a la base.
     */
    public function test_a_date_field_round_trips_through_the_real_create_and_find_path(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'foundedOn', 'founded_on', FieldType::Date, nullable: true);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Vendor', ['foundedOn' => '2020-05-15'], $camila);

        $row = $this->dataAccess->find('Vendor', $id, $camila);
        self::assertNotNull($row);
        self::assertSame('2020-05-15', $row['foundedOn']);
    }

    public function test_a_matrix_field_stores_rows_as_json_and_reads_them_back_as_an_array(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField(
            'Vendor', 'charges', 'charges', FieldType::Matrix, nullable: true,
            matrixColumns: MatrixColumn::parseLines("concept,Concepto,texto
amount,Monto,numero"),
        );

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Vendor', ['charges' => [['concept' => 'Envío', 'amount' => '10']]], $camila);

        $row = $this->dataAccess->find('Vendor', $id, $camila);
        self::assertNotNull($row);
        self::assertEquals([['concept' => 'Envío', 'amount' => 10]], $row['charges']);

        $this->expectException(\Xplaya\Core\Access\Exception\InvalidMatrixValueException::class);
        $this->dataAccess->create('Vendor', ['charges' => [['nope' => 'x']]], $camila);
    }

    public function test_an_action_matrix_adds_the_base_columns_offers_codes_and_keeps_the_chosen_action(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField(
            'Vendor', 'actions', 'actions', FieldType::Matrix, nullable: true,
            matrixColumns: MatrixColumn::parseLines('value,Valor,numero'),
            matrixActions: true,
        );

        $field = $this->entities->get('Vendor')->fieldByLogicalName('actions');
        self::assertNotNull($field);
        self::assertTrue($field->matrixActions);
        self::assertSame(['code', 'label', 'selected', 'value'], array_map(static fn (MatrixColumn $c) => $c->name, $field->matrixColumns));

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        // A rule offers the actions as a plain list of codes.
        $id = $this->dataAccess->create('Vendor', ['actions' => 'approve,reject'], $camila);
        $row = $this->dataAccess->find('Vendor', $id, $camila);
        self::assertSame(['approve', 'reject'], array_column($row['actions'], 'code'));
        self::assertSame('Approve', $row['actions'][0]['label']);

        $chosen = \Xplaya\Core\Access\MatrixValue::withSelected($row['actions'], 'approve');
        $this->dataAccess->update('Vendor', $id, ['actions' => $chosen], $camila);

        // The chosen action cannot change afterwards, but other cells can.
        $other = \Xplaya\Core\Access\MatrixValue::withSelected($row['actions'], 'reject');
        try {
            $this->dataAccess->update('Vendor', $id, ['actions' => $other], $camila);
            self::fail('The chosen action must not change.');
        } catch (\Xplaya\Core\Access\Exception\InvalidActionResponseException) {
            self::addToAssertionCount(1);
        }
        $chosen[0]['value'] = 15;
        $this->dataAccess->update('Vendor', $id, ['actions' => $chosen], $camila);
        self::assertEquals(15, $this->dataAccess->find('Vendor', $id, $camila)['actions'][0]['value']);
    }

    public function test_matrix_columns_can_be_added_relabelled_and_deleted_without_losing_the_kept_data(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'charges', 'charges', FieldType::Matrix, nullable: true, matrixColumns: MatrixColumn::parseLines("concept,Concepto\namount,Monto,numero"));
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $id = $this->dataAccess->create('Vendor', ['charges' => [['concept' => 'Envío', 'amount' => 10]]], $camila);

        // Relabel "concept", delete "amount", add "note".
        $this->synchronizer->setMatrixColumns('Vendor', 'charges', MatrixColumn::parseLines("concept,Detalle\nnote,Nota"));

        $row = $this->dataAccess->find('Vendor', $id, $camila);
        self::assertSame([['concept' => 'Envío']], $row['charges']);
        $this->dataAccess->update('Vendor', $id, ['charges' => [['concept' => 'Envío', 'note' => 'ok']]], $camila);
        self::assertEquals([['concept' => 'Envío', 'note' => 'ok']], $this->dataAccess->find('Vendor', $id, $camila)['charges']);

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->setMatrixColumns('Vendor', 'charges', MatrixColumn::parseLines('concept,Detalle,numero'));
    }

    public function test_the_columns_saved_from_the_edit_screen_are_what_the_edit_screen_reads_back(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'actions', 'actions', FieldType::Matrix, nullable: true, matrixColumns: MatrixColumn::parseLines('value,Valor,numero'), matrixActions: true);

        $this->synchronizer->setMatrixColumns('Vendor', 'actions', MatrixColumn::parseLines("value,Valor,numero\ncolor,Color"));

        $current = $this->synchronizer->findFieldForEdit('Vendor', 'actions');
        self::assertSame(['code', 'label', 'selected', 'value', 'color'], array_map(static fn (MatrixColumn $c) => $c->name, $current['matrixColumns']));
    }

    public function test_an_action_matrix_keeps_its_base_columns_when_the_extras_change(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'actions', 'actions', FieldType::Matrix, nullable: true, matrixColumns: MatrixColumn::parseLines('value,Valor,numero'), matrixActions: true);

        $this->synchronizer->setMatrixColumns('Vendor', 'actions', MatrixColumn::parseLines('reason,Motivo'));

        $field = $this->entities->get('Vendor')->fieldByLogicalName('actions');
        self::assertSame(['code', 'label', 'selected', 'reason'], array_map(static fn (MatrixColumn $c) => $c->name, $field->matrixColumns));
    }

    public function test_an_action_matrix_rejects_an_extra_column_that_repeats_a_base_one(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->addField('Vendor', 'actions', 'actions', FieldType::Matrix, nullable: true, matrixColumns: MatrixColumn::parseLines('code'), matrixActions: true);
    }

    public function test_a_matrix_field_needs_columns_and_only_a_matrix_accepts_them(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');

        try {
            $this->synchronizer->addField('Vendor', 'charges', 'charges', FieldType::Matrix, nullable: true);
            self::fail('A matrix without columns must be rejected.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->synchronizer->addField('Vendor', 'code', 'code', FieldType::String, nullable: true, matrixColumns: MatrixColumn::parseLines('a'));
    }

    /**
     * B045: 'Date'/'Time' solo participan de SUPPORTED_TYPE_TRANSITIONS
     * como ORIGEN hacia String, nunca como destino - mismo mecanismo que ya
     * cubre DateTime -> String.
     */
    public function test_a_date_field_can_change_type_to_string(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'foundedOn', 'founded_on', FieldType::Date, nullable: true);

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $this->dataAccess->create('Vendor', ['foundedOn' => '2020-05-15'], $camila);

        $jobId = $this->synchronizer->changeFieldType('Vendor', 'foundedOn', 'foundedOnLegacy', 'founded_on_legacy', FieldType::String);
        self::assertNotSame('', $jobId);

        $row = $this->connection->fetchAssociative(
            "SELECT DATA_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'founded_on_legacy'",
        );
        self::assertNotFalse($row);
        self::assertSame('varchar', $row['DATA_TYPE']);
    }

    /**
     * El caso de uso real: el turno de caja abierto de quien está
     * guardando se completa solo al crear una venta.
     */
    public function test_a_default_expression_looks_up_a_record_of_the_person_saving(): void
    {
        $this->synchronizer->createEntity('Turno', 'turno');
        $this->synchronizer->addField('Turno', 'estado', 'estado', FieldType::String, nullable: true);
        $this->synchronizer->createEntity('Venta', 'venta');
        $this->synchronizer->addField('Venta', 'turnoRef', 'turno_ref', FieldType::String, nullable: true);
        $this->synchronizer->setFieldDefaultExpression('Venta', 'turnoRef', "lookup('Turno', {assignedUserId: currentUser(), estado: 'abierto'})");

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $otro = new UserContext('user-otro', ['role-admin'], [], UserType::Regular);

        $turnoCamila = $this->dataAccess->create('Turno', ['estado' => 'abierto'], $camila);
        $this->dataAccess->create('Turno', ['estado' => 'abierto'], $otro);
        $this->dataAccess->create('Turno', ['estado' => 'cerrado'], $camila);

        self::assertSame(['turnoRef' => $turnoCamila], $this->dataAccess->evaluatedDefaults('Venta', $camila), 'solo el turno abierto de quien guarda, no el de otra persona ni uno cerrado');

        $ventaId = $this->dataAccess->create('Venta', [], $camila);
        self::assertSame($turnoCamila, $this->connection->fetchOne('SELECT turno_ref FROM xplaya_venta WHERE id = ?', [$ventaId]));

        $manual = $this->dataAccess->create('Venta', ['turnoRef' => 'a-mano'], $camila);
        self::assertSame('a-mano', $this->connection->fetchOne('SELECT turno_ref FROM xplaya_venta WHERE id = ?', [$manual]), 'lo que la persona escribe siempre gana');
    }

    public function test_a_default_expression_that_finds_nothing_leaves_the_field_empty(): void
    {
        $this->synchronizer->createEntity('Turno', 'turno');
        $this->synchronizer->addField('Turno', 'estado', 'estado', FieldType::String, nullable: true);
        $this->synchronizer->createEntity('Venta', 'venta');
        $this->synchronizer->addField('Venta', 'turnoRef', 'turno_ref', FieldType::String, nullable: true);
        $this->synchronizer->setFieldDefaultExpression('Venta', 'turnoRef', "lookup('Turno', {assignedUserId: currentUser(), estado: 'abierto'})");

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        self::assertSame([], $this->dataAccess->evaluatedDefaults('Venta', $camila));
        $ventaId = $this->dataAccess->create('Venta', [], $camila);
        self::assertNull($this->connection->fetchOne('SELECT turno_ref FROM xplaya_venta WHERE id = ?', [$ventaId]));
    }

    public function test_a_default_expression_with_a_syntax_error_is_rejected_when_saved_and_can_be_removed(): void
    {
        $this->synchronizer->createEntity('Venta', 'venta');
        $this->synchronizer->addField('Venta', 'turnoRef', 'turno_ref', FieldType::String, nullable: true);

        try {
            $this->synchronizer->setFieldDefaultExpression('Venta', 'turnoRef', "lookup('Turno', {");
            self::fail('una expresión con error de sintaxis tiene que rechazarse al guardar');
        } catch (\InvalidArgumentException) {
            // esperado
        }

        $this->synchronizer->setFieldDefaultExpression('Venta', 'turnoRef', "'fijo'");
        self::assertSame("'fijo'", $this->entities->get('Venta')->fieldByLogicalName('turnoRef')->defaultExpression);

        $this->synchronizer->setFieldDefaultExpression('Venta', 'turnoRef', '');
        self::assertNull($this->entities->get('Venta')->fieldByLogicalName('turnoRef')->defaultExpression);
    }
}
