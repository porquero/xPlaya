<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Domain\Entity;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Domain\Entity\AccountDefinition;
use Xplaya\Core\Domain\Entity\ContactDefinition;
use Xplaya\Core\Domain\Entity\EntityRegistry;
use Xplaya\Core\Domain\Entity\FieldVisibility;
use Xplaya\Core\Domain\Entity\RoleDefinition;
use Xplaya\Core\Domain\Entity\TaskDefinition;
use Xplaya\Core\Domain\Entity\TeamDefinition;
use Xplaya\Core\Domain\Entity\UserDefinition;

/**
 * Covers the camelCase/logical <-> snake_case/column split (docs/04) and the
 * Clase/Modelo/Layout structure it rides on. Pure PHP, no container, no
 * database - the registry takes a plain array here and a tagged iterator in
 * production (docs/07 §3.1).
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

    public function test_toMeta_allowed_fields_excludes_system_and_internal_fields(): void
    {
        $meta = $this->registry->get('Account')->toMeta();

        self::assertContains('creditLimit', $meta->allowedFields);
        self::assertNotContains('id', $meta->allowedFields);
        self::assertNotContains('createdAt', $meta->allowedFields);
    }

    public function test_password_hash_is_internal_and_never_reaches_allowed_fields(): void
    {
        $user = $this->registry->get('User');

        self::assertSame(FieldVisibility::Internal, $user->fieldByLogicalName('passwordHash')?->visibility);
        self::assertNotContains('passwordHash', $user->toMeta()->allowedFields);
    }

    public function test_user_team_role_do_not_support_own_or_team_scope(): void
    {
        foreach (['User', 'Team', 'Role'] as $entityType) {
            $definition = $this->registry->get($entityType);
            self::assertFalse($definition->supportsOwnScope(), "{$entityType} should not support 'own' scope in Phase 1");
            self::assertFalse($definition->supportsTeamScope(), "{$entityType} should not support 'team' scope in Phase 1");
        }
    }

    public function test_every_layout_field_exists_on_the_entity(): void
    {
        foreach ($this->registry->all() as $entityName => $definition) {
            $layout = $definition->layout();
            foreach ([...$layout->listFields, ...$layout->detailFields] as $fieldName) {
                self::assertNotNull(
                    $definition->fieldByLogicalName($fieldName),
                    "{$entityName}: layout references unknown field '{$fieldName}'",
                );
            }
        }
    }

    public function test_logical_names_are_camel_case_and_columns_are_snake_case(): void
    {
        foreach ($this->registry->all() as $entityName => $definition) {
            foreach ($definition->fields() as $field) {
                self::assertStringNotContainsString('_', $field->logicalName, "{$entityName}.{$field->logicalName}");
                self::assertSame(strtolower($field->column), $field->column, "{$entityName}.{$field->column}");
            }
        }
    }
}
