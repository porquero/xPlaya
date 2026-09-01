<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Schema;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Schema\Definition\AccountDefinition;
use Xplaya\Core\Schema\Definition\ContactDefinition;
use Xplaya\Core\Schema\Definition\RoleDefinition;
use Xplaya\Core\Schema\Definition\TaskDefinition;
use Xplaya\Core\Schema\Definition\TeamDefinition;
use Xplaya\Core\Schema\Definition\UserDefinition;
use Xplaya\Core\Schema\EntityRegistry;

/**
 * Cubre el corte camelCase/logico <-> snake_case/columna (docs/04) y la
 * estructura Clase/Modelo/Layout sobre la que viaja. PHP puro, sin
 * contenedor y sin base: el registro recibe un array aca y un
 * tagged_iterator en produccion (docs/07 §3.1).
 *
 * Ojo con lo que este archivo NO hace: nunca toca una EntityDefinition
 * despues de construirla. Todo pasa por el EntityMeta que devuelve el
 * registro, que es exactamente lo unico que ve el motor (docs/04 §1). Si
 * manana el origen de las definiciones fuera la tabla entity_definition,
 * este test seguiria valiendo sin cambiar una linea.
 */
final class EntityRegistryTest extends TestCase
{
    private EntityRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new EntityRegistry([
            new UserDefinition(),
            new TeamDefinition(),
            new RoleDefinition(),
            new AccountDefinition(),
            new ContactDefinition(),
            new TaskDefinition(),
        ]);
    }

    public function test_all_six_fixed_entities_are_registered(): void
    {
        self::assertSame(
            ['User', 'Team', 'Role', 'Account', 'Contact', 'Task'],
            array_keys($this->registry->all()),
        );
    }

    public function test_unknown_entity_throws(): void
    {
        $this->expectException(UnknownEntityException::class);
        $this->registry->get('NotAnEntity');
    }

    public function test_two_definitions_claiming_the_same_entity_fail_loudly(): void
    {
        $registry = new EntityRegistry([new AccountDefinition(), new AccountDefinition()]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/Duplicate entity definition for "Account"/');
        $registry->all();
    }

    public function test_account_camel_case_maps_to_its_snake_case_column(): void
    {
        $account = $this->registry->get('Account');

        self::assertSame('credit_limit', $account->columnFor('creditLimit'));
        self::assertSame('creditLimit', $account->logicalNameFor('credit_limit'));
    }

    public function test_unknown_field_throws_instead_of_passing_through(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->registry->get('Account')->columnFor('doesNotExist');
    }

    public function test_securable_fields_exclude_system_and_internal_fields(): void
    {
        $meta = $this->registry->get('Account');

        self::assertContains('creditLimit', $meta->securableFieldNames());
        self::assertNotContains('id', $meta->securableFieldNames());
        self::assertNotContains('createdAt', $meta->securableFieldNames());
    }

    public function test_password_hash_is_internal_and_never_reaches_securable_fields(): void
    {
        $user = $this->registry->get('User');

        self::assertSame(FieldVisibility::Internal, $user->fieldByLogicalName('passwordHash')?->visibility);
        self::assertNotContains('passwordHash', $user->securableFieldNames());
    }

    public function test_user_team_role_do_not_support_own_or_team_scope(): void
    {
        foreach (['User', 'Team', 'Role'] as $entityType) {
            $meta = $this->registry->get($entityType);
            self::assertFalse($meta->supportsOwnScope, "{$entityType} no soporta alcance 'own' en la Fase 1");
            self::assertFalse($meta->supportsTeamScope, "{$entityType} no soporta alcance 'team' en la Fase 1");
        }
    }

    public function test_every_layout_field_exists_on_the_entity(): void
    {
        foreach ($this->registry->all() as $entityName => $meta) {
            foreach ([...$meta->layout->listFields, ...$meta->layout->detailFields] as $fieldName) {
                self::assertNotNull(
                    $meta->fieldByLogicalName($fieldName),
                    "{$entityName}: el layout referencia un campo inexistente '{$fieldName}'",
                );
            }
        }
    }

    public function test_logical_names_are_camel_case_and_columns_are_snake_case(): void
    {
        foreach ($this->registry->all() as $entityName => $meta) {
            foreach ($meta->fields as $field) {
                self::assertStringNotContainsString('_', $field->logicalName, "{$entityName}.{$field->logicalName}");
                self::assertSame(strtolower($field->column), $field->column, "{$entityName}.{$field->column}");
            }
        }
    }

    /**
     * El registro memoiza toMeta(): dos llamadas devuelven la MISMA
     * instancia, no dos equivalentes. Importa porque EntityMeta se compara
     * por identidad en varios puntos del motor y porque construirlo en cada
     * lectura seria caro en un listado.
     */
    public function test_meta_is_memoised_not_rebuilt_on_every_call(): void
    {
        self::assertSame($this->registry->get('Account'), $this->registry->get('Account'));
    }
}
