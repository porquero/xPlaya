<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\InvalidEnumValueException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * SchemaSynchronizer::addEnumValue()/renameEnumValueLabel()/deleteEnumValue()
 * end to end (B007, catálogo de valores para FieldType::Enum), a través del
 * contenedor y una base real - mismo espíritu que SchemaSynchronizerTest,
 * pero centrado en el catálogo en sí y en la validación de FORMA que
 * RowMapper::assertEnumValue() agrega al camino de escritura compartido de
 * DataAccess::create()/update().
 *
 * Fixture reload copiado de SchemaSynchronizerTest::reloadFixtures().
 */
final class FieldEnumValueTest extends KernelTestCase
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

    private function createVendorWithStatusField(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor');
        $this->synchronizer->addField('Vendor', 'status', 'status', FieldType::Enum, nullable: true);
    }

    public function test_added_values_are_visible_through_entity_meta_in_order(): void
    {
        $this->createVendorWithStatusField();

        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');
        $this->synchronizer->addEnumValue('Vendor', 'status', 'in_progress', 'En curso');

        $options = $this->entities->get('Vendor')->fieldByLogicalName('status')->enumOptions;

        self::assertCount(2, $options);
        self::assertSame('not_started', $options[0]->value);
        self::assertSame('No iniciada', $options[0]->label);
        self::assertSame('in_progress', $options[1]->value);
        self::assertSame('En curso', $options[1]->label);
    }

    public function test_duplicate_value_is_rejected(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');

        $this->expectException(\LogicException::class);
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'Otra etiqueta');
    }

    public function test_renaming_a_value_label_never_changes_the_stored_value(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');

        $valueId = $this->synchronizer->enumValuesForField('Vendor', 'status')[0]['id'];
        $this->synchronizer->renameEnumValueLabel('Vendor', 'status', $valueId, 'Sin iniciar');

        $options = $this->entities->get('Vendor')->fieldByLogicalName('status')->enumOptions;
        self::assertCount(1, $options);
        self::assertSame('not_started', $options[0]->value);
        self::assertSame('Sin iniciar', $options[0]->label);
    }

    public function test_deleting_a_value_removes_it_from_the_catalog(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');
        $this->synchronizer->addEnumValue('Vendor', 'status', 'in_progress', 'En curso');

        $notStartedId = $this->synchronizer->enumValuesForField('Vendor', 'status')[0]['id'];
        $this->synchronizer->deleteEnumValue('Vendor', 'status', $notStartedId);

        $options = $this->entities->get('Vendor')->fieldByLogicalName('status')->enumOptions;
        self::assertCount(1, $options);
        self::assertSame('in_progress', $options[0]->value);
    }

    public function test_writing_a_value_outside_the_catalog_is_rejected(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $this->expectException(InvalidEnumValueException::class);
        $this->dataAccess->create('Vendor', ['status' => 'not_a_real_value'], $camila);
    }

    public function test_writing_a_cataloged_value_succeeds(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $id = $this->dataAccess->create('Vendor', ['status' => 'not_started'], $camila);
        $vendor = $this->dataAccess->find('Vendor', $id, $camila);

        self::assertSame('not_started', $vendor['status']);
    }

    /**
     * Un Enum recién creado, sin ningún valor cargado todavía, se comporta
     * como texto libre - mismo criterio que un Teléfono/Correo/Web vacío
     * (RowMapper::toColumns() solo valida cuando $enumOptions no está
     * vacío).
     */
    public function test_enum_field_without_any_catalog_value_accepts_any_string(): void
    {
        $this->createVendorWithStatusField();

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $id = $this->dataAccess->create('Vendor', ['status' => 'lo que sea'], $camila);
        $vendor = $this->dataAccess->find('Vendor', $id, $camila);

        self::assertSame('lo que sea', $vendor['status']);
    }

    public function test_a_value_id_from_another_field_is_rejected(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addField('Vendor', 'priority', 'priority', FieldType::Enum, nullable: true);

        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');
        $statusValueId = $this->synchronizer->enumValuesForField('Vendor', 'status')[0]['id'];

        $this->expectException(\LogicException::class);
        $this->synchronizer->deleteEnumValue('Vendor', 'priority', $statusValueId);
    }

    public function test_a_deprecated_fields_catalog_cannot_be_modified(): void
    {
        $this->createVendorWithStatusField();

        $this->connection->executeStatement(
            "UPDATE xplaya_field_definition SET deprecated = 1 WHERE column_name = 'status'",
        );

        $this->expectException(\LogicException::class);
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');
    }

    /**
     * SchemaSynchronizer::saveEnumValues() (B046) - el botón
     * "Guardar" único de la pantalla "Valores" que reemplaza al POST por
     * fila (renameEnumValueLabel() vía un controlador propio, retirado).
     */
    public function test_save_enum_values_updates_several_labels_in_one_call(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');
        $this->synchronizer->addEnumValue('Vendor', 'status', 'in_progress', 'En curso');

        $values = $this->synchronizer->enumValuesForField('Vendor', 'status');
        $notStartedId = $values[0]['id'];
        $inProgressId = $values[1]['id'];

        $this->synchronizer->saveEnumValues('Vendor', 'status', [
            $notStartedId => 'Sin iniciar',
            $inProgressId => '🔥 En curso',
        ], '', '');

        $options = $this->entities->get('Vendor')->fieldByLogicalName('status')->enumOptions;
        self::assertSame('Sin iniciar', $options[0]->label);
        self::assertSame('🔥 En curso', $options[1]->label);
    }

    public function test_save_enum_values_also_adds_a_new_value_in_the_same_call(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');
        $valueId = $this->synchronizer->enumValuesForField('Vendor', 'status')[0]['id'];

        $this->synchronizer->saveEnumValues('Vendor', 'status', [
            $valueId => 'Sin iniciar',
        ], 'done', 'Terminado');

        $options = $this->entities->get('Vendor')->fieldByLogicalName('status')->enumOptions;
        self::assertCount(2, $options);
        self::assertSame('Sin iniciar', $options[0]->label);
        self::assertSame('done', $options[1]->value);
        self::assertSame('Terminado', $options[1]->label);
    }

    public function test_save_enum_values_leaves_unchanged_labels_untouched(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');
        $valueId = $this->synchronizer->enumValuesForField('Vendor', 'status')[0]['id'];

        $before = $this->connection->fetchAssociative(
            'SELECT modified_at FROM xplaya_field_enum_value WHERE id = ?',
            [$valueId],
        );

        // Manda la MISMA etiqueta que ya tenía - no debería tocar la fila.
        $this->synchronizer->saveEnumValues('Vendor', 'status', [
            $valueId => 'No iniciada',
        ], '', '');

        $after = $this->connection->fetchAssociative(
            'SELECT modified_at FROM xplaya_field_enum_value WHERE id = ?',
            [$valueId],
        );

        self::assertSame($before['modified_at'], $after['modified_at']);
    }

    public function test_save_enum_values_rejects_an_empty_label_without_writing_anything(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');
        $this->synchronizer->addEnumValue('Vendor', 'status', 'in_progress', 'En curso');

        $values = $this->synchronizer->enumValuesForField('Vendor', 'status');
        $notStartedId = $values[0]['id'];
        $inProgressId = $values[1]['id'];

        try {
            $this->synchronizer->saveEnumValues('Vendor', 'status', [
                $notStartedId => 'Sin iniciar',
                $inProgressId => '   ',
            ], '', '');
            self::fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
            // esperado
        }

        // Ni siquiera la etiqueta válida ($notStartedId) debería haberse
        // escrito - todo se valida antes de tocar la base.
        $options = $this->entities->get('Vendor')->fieldByLogicalName('status')->enumOptions;
        self::assertSame('No iniciada', $options[0]->label);
        self::assertSame('En curso', $options[1]->label);
    }

    public function test_save_enum_values_rejects_a_duplicate_new_value_without_writing_the_label_changes(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');
        $valueId = $this->synchronizer->enumValuesForField('Vendor', 'status')[0]['id'];

        try {
            $this->synchronizer->saveEnumValues('Vendor', 'status', [
                $valueId => 'Sin iniciar',
            ], 'not_started', 'Duplicado');
            self::fail('Expected a LogicException.');
        } catch (\LogicException) {
            // esperado
        }

        $options = $this->entities->get('Vendor')->fieldByLogicalName('status')->enumOptions;
        self::assertCount(1, $options);
        self::assertSame('No iniciada', $options[0]->label);
    }

    public function test_save_enum_values_rejects_a_value_id_that_does_not_belong_to_the_field(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addField('Vendor', 'priority', 'priority', FieldType::Enum, nullable: true);
        $this->synchronizer->addEnumValue('Vendor', 'priority', 'high', 'Alta');
        $priorityValueId = $this->synchronizer->enumValuesForField('Vendor', 'priority')[0]['id'];

        $this->expectException(\LogicException::class);
        $this->synchronizer->saveEnumValues('Vendor', 'status', [
            $priorityValueId => 'Lo que sea',
        ], '', '');
    }

    public function test_save_enum_values_on_a_deprecated_field_is_rejected(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'not_started', 'No iniciada');
        $valueId = $this->synchronizer->enumValuesForField('Vendor', 'status')[0]['id'];

        $this->connection->executeStatement(
            "UPDATE xplaya_field_definition SET deprecated = 1 WHERE column_name = 'status'",
        );

        $this->expectException(\LogicException::class);
        $this->synchronizer->saveEnumValues('Vendor', 'status', [
            $valueId => 'Sin iniciar',
        ], '', '');
    }

    public function test_enum_values_can_carry_a_preset_or_custom_hex_color(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'a', 'A', '#2FB344');
        $this->synchronizer->addEnumValue('Vendor', 'status', 'b', 'B');
        $ids = array_column($this->synchronizer->enumValuesForField('Vendor', 'status'), 'id');

        $this->synchronizer->saveEnumValues('Vendor', 'status', [$ids[0] => 'A', $ids[1] => 'B'], '', '', [$ids[1] => '#1A73E8'], null);

        $options = $this->entities->get('Vendor')->fieldByLogicalName('status')->enumOptions;
        self::assertSame('#2fb344', $options[0]->color);
        self::assertSame('#1a73e8', $options[1]->color);

        $this->synchronizer->saveEnumValues('Vendor', 'status', [$ids[0] => 'A'], 'c', 'C', [$ids[0] => ''], '#d63939');
        $options = $this->entities->get('Vendor')->fieldByLogicalName('status')->enumOptions;
        self::assertNull($options[0]->color);
        self::assertSame('#d63939', $options[2]->color);
    }

    public function test_an_invalid_hex_color_is_rejected_without_writing_anything(): void
    {
        $this->createVendorWithStatusField();
        $this->synchronizer->addEnumValue('Vendor', 'status', 'a', 'A');
        $id = $this->synchronizer->enumValuesForField('Vendor', 'status')[0]['id'];

        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->synchronizer->saveEnumValues('Vendor', 'status', [$id => 'Nueva'], '', '', [$id => 'rojo']);
        } finally {
            self::assertSame('A', $this->synchronizer->enumValuesForField('Vendor', 'status')[0]['label']);
        }
    }
}
