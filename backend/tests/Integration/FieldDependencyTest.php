<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\ConditionalRequiredFieldException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Dependencia dinámica de campos de punta a punta: guardado y validación de
 * las reglas (SchemaSynchronizer::setFieldDependencies()) y su efecto real en
 * DataAccess::create()/update(), a través del contenedor y una base real.
 *
 * Escenario: un reclamo con "Estado" (lista: abierto/rechazado/cerrado),
 * "Motivo" (texto) y "Prioridad" (texto). El motivo solo se muestra cuando el
 * estado es "rechazado" y solo entonces es obligatorio.
 */
final class FieldDependencyTest extends KernelTestCase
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
        $this->createClaimEntity();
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

    private function createClaimEntity(): void
    {
        $this->synchronizer->createEntity('Claim', 'claim');
        $this->synchronizer->addField('Claim', 'status', 'status', FieldType::Enum, nullable: true);
        $this->synchronizer->addEnumValue('Claim', 'status', 'open', 'Abierto');
        $this->synchronizer->addEnumValue('Claim', 'status', 'rejected', 'Rechazado');
        $this->synchronizer->addEnumValue('Claim', 'status', 'closed', 'Cerrado');
        $this->synchronizer->addField('Claim', 'reason', 'reason', FieldType::String, nullable: true);
        $this->synchronizer->addField('Claim', 'priority', 'priority', FieldType::String, nullable: true);
        $this->synchronizer->addField('Claim', 'urgent', 'urgent', FieldType::Bool, nullable: true);
    }

    private function camila(): UserContext
    {
        return new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    /** @return array<int, array<string, mixed>> */
    private function reasonRules(): array
    {
        return [
            ['targetField' => 'reason', 'effect' => 'visible', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['rejected']],
            ['targetField' => 'reason', 'effect' => 'required', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['rejected']],
        ];
    }

    public function test_saved_rules_travel_inside_entity_meta(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        $rules = $this->entities->get('Claim')->fieldDependencies;

        self::assertCount(2, $rules);
        self::assertSame('reason', $rules[0]->targetField);
        self::assertSame(['rejected'], $rules[0]->values);
    }

    public function test_saving_replaces_every_previous_rule_and_empty_clears_them(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());
        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'priority', 'effect' => 'visible', 'controllerField' => 'reason', 'operator' => 'notEmpty'],
        ]);

        self::assertCount(1, $this->entities->get('Claim')->fieldDependencies);

        $this->synchronizer->setFieldDependencies('Claim', []);

        self::assertSame([], $this->entities->get('Claim')->fieldDependencies);
    }

    public function test_a_catalog_value_that_does_not_exist_is_rejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('no está entre los valores');

        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'reason', 'effect' => 'visible', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['inventado']],
        ]);
    }

    public function test_a_plain_text_controller_only_accepts_empty_and_not_empty(): void
    {
        $this->expectException(\LogicException::class);

        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'priority', 'effect' => 'visible', 'controllerField' => 'reason', 'operator' => 'equals', 'values' => ['x']],
        ]);
    }

    public function test_a_boolean_controller_only_compares_with_yes_or_no(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'priority', 'effect' => 'visible', 'controllerField' => 'urgent', 'operator' => 'equals', 'values' => ['1']],
        ]);
        self::assertCount(1, $this->entities->get('Claim')->fieldDependencies);

        $this->expectException(\LogicException::class);

        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'priority', 'effect' => 'visible', 'controllerField' => 'urgent', 'operator' => 'equals', 'values' => ['quizás']],
        ]);
    }

    public function test_a_field_cannot_depend_on_itself_nor_form_a_cycle(): void
    {
        try {
            $this->synchronizer->setFieldDependencies('Claim', [
                ['targetField' => 'reason', 'effect' => 'visible', 'controllerField' => 'reason', 'operator' => 'notEmpty'],
            ]);
            self::fail('Se esperaba un rechazo por auto-dependencia.');
        } catch (\LogicException) {
            self::assertTrue(true);
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('ciclo');

        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'reason', 'effect' => 'visible', 'controllerField' => 'priority', 'operator' => 'notEmpty'],
            ['targetField' => 'priority', 'effect' => 'visible', 'controllerField' => 'reason', 'operator' => 'notEmpty'],
        ]);
    }

    public function test_an_unknown_field_is_rejected_and_nothing_is_written(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        try {
            $this->synchronizer->setFieldDependencies('Claim', [
                ['targetField' => 'noExiste', 'effect' => 'visible', 'controllerField' => 'status', 'operator' => 'notEmpty'],
            ]);
            self::fail('Se esperaba un rechazo por campo desconocido.');
        } catch (\LogicException) {
            self::assertCount(2, $this->entities->get('Claim')->fieldDependencies, 'un guardado rechazado no toca las reglas vigentes');
        }
    }

    public function test_create_requires_the_field_only_when_the_condition_holds(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        // Estado distinto: el motivo no se exige.
        $id = $this->dataAccess->create('Claim', ['status' => 'open'], $this->camila());
        self::assertNotSame('', $id);

        // Estado "rechazado" sin motivo: se rechaza.
        try {
            $this->dataAccess->create('Claim', ['status' => 'rejected'], $this->camila());
            self::fail('Se esperaba ConditionalRequiredFieldException.');
        } catch (ConditionalRequiredFieldException $e) {
            self::assertSame('reason', $e->field);
            self::assertSame('status', $e->controllerField);
        }

        // Con motivo, se guarda.
        $okId = $this->dataAccess->create('Claim', ['status' => 'rejected', 'reason' => 'Sin respaldo'], $this->camila());
        self::assertSame('Sin respaldo', $this->dataAccess->find('Claim', $okId, $this->camila())['reason']);
    }

    public function test_a_hidden_field_sent_with_a_value_is_emptied_on_create(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        $id = $this->dataAccess->create('Claim', ['status' => 'open', 'reason' => 'dato fantasma'], $this->camila());

        self::assertNull($this->dataAccess->find('Claim', $id, $this->camila())['reason']);
    }

    public function test_update_that_hides_a_field_empties_it(): void
    {
        $id = $this->dataAccess->create('Claim', ['status' => 'rejected', 'reason' => 'Sin respaldo'], $this->camila());
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        $this->dataAccess->update('Claim', $id, ['status' => 'closed'], $this->camila());

        self::assertNull($this->dataAccess->find('Claim', $id, $this->camila())['reason']);
    }

    public function test_update_that_makes_a_field_required_without_it_is_rejected(): void
    {
        $id = $this->dataAccess->create('Claim', ['status' => 'open'], $this->camila());
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        $this->expectException(ConditionalRequiredFieldException::class);

        $this->dataAccess->update('Claim', $id, ['status' => 'rejected'], $this->camila());
    }

    public function test_update_that_makes_a_field_required_and_fills_it_succeeds(): void
    {
        $id = $this->dataAccess->create('Claim', ['status' => 'open'], $this->camila());
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        $this->dataAccess->update('Claim', $id, ['status' => 'rejected', 'reason' => 'Duplicado'], $this->camila());

        self::assertSame('Duplicado', $this->dataAccess->find('Claim', $id, $this->camila())['reason']);
    }

    public function test_an_old_record_that_no_longer_complies_can_still_be_edited_elsewhere(): void
    {
        // El registro nació "rechazado" y sin motivo, antes de que existiera la regla.
        $id = $this->dataAccess->create('Claim', ['status' => 'rejected'], $this->camila());
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        $this->dataAccess->update('Claim', $id, ['priority' => 'alta'], $this->camila());

        self::assertSame('alta', $this->dataAccess->find('Claim', $id, $this->camila())['priority']);
    }

    public function test_explicitly_emptying_a_required_field_is_rejected_even_on_an_old_record(): void
    {
        $id = $this->dataAccess->create('Claim', ['status' => 'rejected', 'reason' => 'Motivo'], $this->camila());
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        $this->expectException(ConditionalRequiredFieldException::class);

        $this->dataAccess->update('Claim', $id, ['reason' => ''], $this->camila());
    }

    public function test_chained_visibility_a_hidden_controller_counts_as_empty(): void
    {
        // priority se muestra solo si reason tiene valor; reason solo si status = rejected.
        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'reason', 'effect' => 'visible', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['rejected']],
            ['targetField' => 'priority', 'effect' => 'visible', 'controllerField' => 'reason', 'operator' => 'notEmpty'],
        ]);

        $id = $this->dataAccess->create('Claim', ['status' => 'open', 'reason' => 'x', 'priority' => 'alta'], $this->camila());
        $row = $this->dataAccess->find('Claim', $id, $this->camila());

        self::assertNull($row['reason']);
        self::assertNull($row['priority']);
    }

    public function test_deleting_a_field_removes_its_rules(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        $this->synchronizer->deleteField('Claim', 'reason');

        self::assertSame([], $this->entities->get('Claim')->fieldDependencies);
    }

    public function test_a_catalog_value_used_by_a_rule_cannot_be_deleted(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->reasonRules());

        $rejected = null;
        foreach ($this->synchronizer->enumValuesForField('Claim', 'status') as $value) {
            if ($value['value'] === 'rejected') {
                $rejected = $value['id'];
            }
        }
        self::assertNotNull($rejected);

        try {
            $this->synchronizer->deleteEnumValue('Claim', 'status', $rejected);
            self::fail('Se esperaba un rechazo: una regla usa ese valor.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('reason', $e->getMessage());
        }

        // Un valor que ninguna regla usa sí se borra.
        $closed = null;
        foreach ($this->synchronizer->enumValuesForField('Claim', 'status') as $value) {
            if ($value['value'] === 'closed') {
                $closed = $value['id'];
            }
        }
        $this->synchronizer->deleteEnumValue('Claim', 'status', (string) $closed);

        self::assertCount(2, $this->synchronizer->enumValuesForField('Claim', 'status'));
    }

    /** @return array<int, array<string, mixed>> */
    private function readOnlyRule(): array
    {
        return [['targetField' => 'priority', 'effect' => 'readonly', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['closed']]];
    }

    public function test_a_field_read_only_by_dependency_ignores_what_a_person_sends(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->readOnlyRule());

        $id = $this->dataAccess->create('Claim', ['status' => 'open', 'priority' => 'alta'], $this->camila());
        self::assertSame('alta', $this->dataAccess->find('Claim', $id, $this->camila())['priority'], 'con el estado abierto el campo se puede escribir');

        // Cierra el reclamo y, en el mismo guardado, intenta cambiar la prioridad: queda de solo lectura.
        $this->dataAccess->update('Claim', $id, ['status' => 'closed', 'priority' => 'baja'], $this->camila());
        $row = $this->dataAccess->find('Claim', $id, $this->camila());
        self::assertSame('closed', $row['status']);
        self::assertSame('alta', $row['priority'], 'el valor enviado se ignora mientras el campo es de solo lectura');

        $this->dataAccess->update('Claim', $id, ['priority' => 'media'], $this->camila());
        self::assertSame('alta', $this->dataAccess->find('Claim', $id, $this->camila())['priority']);

        $noWrite = $this->dataAccess->create('Claim', ['status' => 'closed', 'priority' => 'x'], $this->camila());
        self::assertNull($this->dataAccess->find('Claim', $noWrite, $this->camila())['priority'], 'tampoco se escribe al crear');
    }

    public function test_a_field_can_be_locked_only_while_the_record_is_being_created(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'priority', 'effect' => 'readonly', 'controllerField' => '@record', 'operator' => 'equals', 'values' => ['new']],
        ]);

        $id = $this->dataAccess->create('Claim', ['status' => 'open', 'priority' => 'alta'], $this->camila());
        self::assertNull($this->dataAccess->find('Claim', $id, $this->camila())['priority'], 'al crear el campo está bloqueado');

        $this->dataAccess->update('Claim', $id, ['priority' => 'media'], $this->camila());
        self::assertSame('media', $this->dataAccess->find('Claim', $id, $this->camila())['priority'], 'después de guardar se puede editar');
    }

    public function test_a_field_can_be_hidden_until_the_record_is_saved(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'reason', 'effect' => 'visible', 'controllerField' => '@record', 'operator' => 'equals', 'values' => ['saved']],
        ]);

        $id = $this->dataAccess->create('Claim', ['status' => 'open', 'reason' => 'x'], $this->camila());
        self::assertNull($this->dataAccess->find('Claim', $id, $this->camila())['reason']);

        $this->dataAccess->update('Claim', $id, ['reason' => 'y'], $this->camila());
        self::assertSame('y', $this->dataAccess->find('Claim', $id, $this->camila())['reason']);
    }

    public function test_a_field_can_be_hidden_while_a_condition_holds(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'reason', 'effect' => 'hidden', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['closed']],
        ]);

        $open = $this->dataAccess->create('Claim', ['status' => 'open', 'reason' => 'a'], $this->camila());
        self::assertSame('a', $this->dataAccess->find('Claim', $open, $this->camila())['reason']);

        $closed = $this->dataAccess->create('Claim', ['status' => 'closed', 'reason' => 'b'], $this->camila());
        self::assertNull($this->dataAccess->find('Claim', $closed, $this->camila())['reason']);
    }

    public function test_the_record_state_only_accepts_new_or_saved(): void
    {
        $this->expectException(\LogicException::class);
        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'priority', 'effect' => 'readonly', 'controllerField' => '@record', 'operator' => 'equals', 'values' => ['maybe']],
        ]);
    }

    public function test_the_system_actor_can_still_write_a_field_read_only_by_dependency(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->readOnlyRule());
        $id = $this->dataAccess->create('Claim', ['status' => 'closed'], $this->camila());

        $system = self::getContainer()->get(\Xplaya\Core\Access\Contract\SystemActorProviderInterface::class)->actor();
        $this->dataAccess->update('Claim', $id, ['priority' => 'sistema'], $system);

        self::assertSame('sistema', $this->dataAccess->find('Claim', $id, $this->camila())['priority']);
    }

    public function test_a_required_field_that_is_read_only_at_the_same_time_is_not_demanded(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'priority', 'effect' => 'required', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['closed']],
            ['targetField' => 'priority', 'effect' => 'readonly', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['closed']],
        ]);

        $id = $this->dataAccess->create('Claim', ['status' => 'closed'], $this->camila());

        self::assertNotSame('', $id, 'no se puede exigir lo que la persona no puede escribir');
    }

    public function test_a_field_marked_read_only_cannot_be_written_by_people_but_can_by_the_system(): void
    {
        $this->synchronizer->setFieldReadOnly('Claim', 'priority', true);

        self::assertNotContains('priority', $this->dataAccess->creatableFieldNames('Claim', $this->camila()));
        self::assertTrue($this->entities->get('Claim')->fieldByLogicalName('priority')?->readOnly);

        try {
            $this->dataAccess->create('Claim', ['status' => 'open', 'priority' => 'alta'], $this->camila());
            self::fail('Se esperaba un rechazo por campo de solo lectura.');
        } catch (\Xplaya\Core\Access\Exception\FieldNotAllowedException) {
            self::assertTrue(true);
        }

        $id = $this->dataAccess->create('Claim', ['status' => 'open'], $this->camila());
        self::assertNotContains('priority', $this->dataAccess->editableFieldNames('Claim', $id, $this->camila()));

        $system = self::getContainer()->get(\Xplaya\Core\Access\Contract\SystemActorProviderInterface::class)->actor();
        $this->dataAccess->update('Claim', $id, ['priority' => 'sistema'], $system);
        self::assertSame('sistema', $this->dataAccess->find('Claim', $id, $this->camila())['priority']);

        $this->synchronizer->setFieldReadOnly('Claim', 'priority', false);
        $this->dataAccess->update('Claim', $id, ['priority' => 'persona'], $this->camila());
        self::assertSame('persona', $this->dataAccess->find('Claim', $id, $this->camila())['priority']);
    }

    public function test_a_read_only_field_still_gets_its_default_value_on_create(): void
    {
        $this->synchronizer->setFieldDefaultExpression('Claim', 'priority', "'normal'");
        $this->synchronizer->setFieldReadOnly('Claim', 'priority', true);

        $id = $this->dataAccess->create('Claim', ['status' => 'open'], $this->camila());

        self::assertSame('normal', $this->dataAccess->find('Claim', $id, $this->camila())['priority']);
    }

    public function test_a_read_only_field_can_only_be_shown_or_hidden_by_a_dependency(): void
    {
        $this->synchronizer->setFieldReadOnly('Claim', 'reason', true);

        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'reason', 'effect' => 'visible', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['rejected']],
        ]);
        self::assertCount(1, $this->entities->get('Claim')->fieldDependencies);

        $this->expectException(\LogicException::class);
        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'reason', 'effect' => 'required', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['rejected']],
        ]);
    }
}
