<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Domain\Entity;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Domain\Entity\EntityRegistry;
use Xplaya\Core\Domain\Entity\FieldVisibility;

/**
 * Covers the camelCase/logical <-> snake_case/column split (docs/04) and
 * the Clase/Modelo/Layout structure it rides on - pure PHP, no database
 * needed. Run with `vendor/bin/phpunit tests/Unit` once `composer install`
 * has been run (see docs/06 for why that has to happen on your machine,
 * not in this sandbox).
 */
final class EntityRegistryTest extends TestCase
{
    public function test_all_six_fixed_entities_are_registered(): void
    {
        self::assertSame(
            ['User', 'Team', 'Role', 'Account', 'Contact', 'Task'],
            array_keys(EntityRegistry::all()),
        );
    }

    public function test_unknown_entity_throws(): void
    {
        $this->expectException(UnknownEntityException::class);
        EntityRegistry::get('NotAnEntity');
    }

    public function test_account_camel_case_maps_to_its_snake_case_column(): void
    {
        $account = EntityRegistry::get('Account');

        self::assertSame('credit_limit', $account->columnFor('creditLimit'));
        self::assertSame('creditLimit', $account->logicalNameFor('credit_limit'));
    }

    public function test_unknown_field_throws_instead_of_passing_through(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EntityRegistry::get('Account')->columnFor('doesNotExist');
    }

    public function test_toMeta_allowed_fields_excludes_system_and_internal_fields(): void
    {
        $meta = EntityRegistry::get('Account')->toMeta();

        self::assertContains('creditLimit', $meta->allowedFields);
        self::assertNotContains('id', $meta->allowedFields);
        self::assertNotContains('createdAt', $meta->allowedFields);
    }

    public function test_password_hash_is_internal_and_never_reaches_allowed_fields(): void
    {
        $user = EntityRegistry::get('User');
        $field = $user->fieldByLogicalName('passwordHash');

        self::assertSame(FieldVisibility::Internal, $field?->visibility);
        self::assertNotContains('passwordHash', $user->toMeta()->allowedFields);
    }

    public function test_user_team_role_do_not_support_own_or_team_scope(): void
    {
        foreach (['User', 'Team', 'Role'] as $entityType) {
            $definition = EntityRegistry::get($entityType);
            self::assertFalse($definition->supportsOwnScope(), "{$entityType} should not support 'own' scope in Phase 1");
            self::assertFalse($definition->supportsTeamScope(), "{$entityType} should not support 'team' scope in Phase 1");
        }
    }

    public function test_every_layout_field_exists_on_the_entity(): void
    {
        foreach (EntityRegistry::all() as $entityName => $definition) {
            $layout = $definition->layout();
            foreach ([...$layout->listFields, ...$layout->detailFields] as $fieldName) {
                self::assertNotNull(
                    $definition->fieldByLogicalName($fieldName),
                    "{$entityName}: layout references unknown field '{$fieldName}'",
                );
            }
        }
    }
}
