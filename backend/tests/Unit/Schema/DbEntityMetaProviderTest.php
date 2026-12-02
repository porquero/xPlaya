<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Schema;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\EntityDefinitionGatewayInterface;
use Xplaya\Core\Access\Contract\FieldEnumValueGatewayInterface;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Schema\DbEntityMetaProvider;

/**
 * Same reasoning as EntityRegistryTest: PHP puro, sin base de datos. The
 * fake gateway below stands in for SchemaGateway's read half - a real
 * schema.sql-backed exercise of the same contract lives in
 * SchemaSynchronizerTest.
 */
final class DbEntityMetaProviderTest extends TestCase
{
    private function fakeGateway(array $entities, array $fieldsByEntityId = []): EntityDefinitionGatewayInterface
    {
        return new class($entities, $fieldsByEntityId) implements EntityDefinitionGatewayInterface {
            public function __construct(
                private readonly array $entities,
                private readonly array $fieldsByEntityId,
            ) {
            }

            public function findReadyEntities(): array
            {
                return $this->entities;
            }

            public function findReadyFields(string $entityDefinitionId): array
            {
                return $this->fieldsByEntityId[$entityDefinitionId] ?? [];
            }
        };
    }

    /**
     * Bug fix (preexistente, ajeno al de 'teams' de más abajo): el
     * constructor real de DbEntityMetaProvider pide un
     * FieldEnumValueGatewayInterface como segundo argumento, sin default -
     * este archivo entero llamaba a `new DbEntityMetaProvider($this->
     * fakeGateway(...))` con un solo argumento desde que ese parámetro se
     * agregó (trabajo de enum-catalog, B007), y nunca se notó
     * porque acá no corre `phpunit` (sin `vendor/` instalado). Ninguno de
     * estos tests toca enums, así que `findAllActive()` devolviendo `[]`
     * alcanza; los demás métodos de la interfaz no los usa
     * DbEntityMetaProvider fuera de ese uno.
     */
    private function fakeEnumGateway(): FieldEnumValueGatewayInterface
    {
        return new class implements FieldEnumValueGatewayInterface {
            public function findAllActive(): array
            {
                return [];
            }

            public function valuesForField(string $fieldDefinitionId): array
            {
                return [];
            }

            public function valueExistsForField(string $fieldDefinitionId, string $value): bool
            {
                return false;
            }

            public function insertValue(string $id, string $fieldDefinitionId, string $value, string $label, int $sortOrder, ?string $color = null): void
            {
            }

            public function updateValueColor(string $id, ?string $color): void
            {
            }

            public function updateValueLabel(string $id, string $label): void
            {
            }

            public function deleteValue(string $id): void
            {
            }
        };
    }

    public function test_an_entity_with_no_business_fields_still_gets_the_full_system_shape(): void
    {
        $provider = new DbEntityMetaProvider($this->fakeGateway([
            ['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => false, 'supportsTeamScope' => false],
        ]), $this->fakeEnumGateway());

        $meta = $provider->get('Vendor');

        self::assertSame(
            ['id', 'createdAt', 'modifiedAt', 'createdById', 'modifiedById', 'deleted'],
            array_map(static fn ($f) => $f->logicalName, $meta->fields),
        );
        self::assertNull($meta->fieldByLogicalName('assignedUserId'));
    }

    public function test_own_scope_adds_assigned_user_id_right_before_deleted(): void
    {
        $provider = new DbEntityMetaProvider($this->fakeGateway([
            ['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => true, 'supportsTeamScope' => false],
        ]), $this->fakeEnumGateway());

        $names = array_map(static fn ($f) => $f->logicalName, $provider->get('Vendor')->fields);

        self::assertSame(['id', 'createdAt', 'modifiedAt', 'createdById', 'modifiedById', 'assignedUserId', 'deleted'], $names);
        self::assertTrue($provider->get('Vendor')->supportsOwnScope);
    }

    /**
     * Bug fix: sin esto, EntityDetailPageController::teams() nunca
     * encontraba una relación llamada 'teams' para una entidad del Entity
     * Manager (a diferencia de TaskDefinition, que la declara a mano) -
     * `DataAccess::relate($type, $id, 'teams', ...)` tiraba
     * InvalidArgumentException (capturada, "Equipos" quedaba siempre
     * vacío) aunque la escritura (`replaceTeams()`, directa sobre
     * `entity_team`) funcionara bien. Invisible hasta que
     * supportsTeamScope pasó a tener default `true` para toda entidad de
     * negocio - antes, ninguna entidad del Entity Manager tenía el flag en
     * `true` para toparse con esto.
     */
    public function test_team_scope_adds_a_teams_relation_to_the_generic_entity_team_table(): void
    {
        $provider = new DbEntityMetaProvider($this->fakeGateway([
            ['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => false, 'supportsTeamScope' => true],
        ]), $this->fakeEnumGateway());

        $meta = $provider->get('Vendor');
        self::assertTrue($meta->supportsTeamScope);

        $teams = null;
        foreach ($meta->relations as $relation) {
            if ($relation->name === 'teams') {
                $teams = $relation;
            }
        }

        self::assertNotNull($teams, 'Expected a "teams" relation when supportsTeamScope is true');
        self::assertSame(RelationType::ManyToMany, $teams->type);
        self::assertSame('Team', $teams->targetEntity);
        self::assertFalse($teams->isManaged, 'must stay out of the generic attach/detach panel, same as Task.teams');
    }

    public function test_no_team_scope_means_no_teams_relation(): void
    {
        $provider = new DbEntityMetaProvider($this->fakeGateway([
            ['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => false, 'supportsTeamScope' => false],
        ]), $this->fakeEnumGateway());

        self::assertSame([], $provider->get('Vendor')->relations);
    }

    public function test_business_fields_land_between_id_and_the_trailing_system_fields(): void
    {
        $provider = new DbEntityMetaProvider($this->fakeGateway(
            [['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => false, 'supportsTeamScope' => false]],
            ['ent-1' => [
                ['logicalName' => 'taxId', 'column' => 'tax_id', 'type' => 'string', 'nullable' => true, 'isPersonalData' => false],
                ['logicalName' => 'active', 'column' => 'active', 'type' => 'bool', 'nullable' => false, 'isPersonalData' => false],
            ]],
        ), $this->fakeEnumGateway());

        $meta = $provider->get('Vendor');

        self::assertSame(
            ['id', 'taxId', 'active', 'createdAt', 'modifiedAt', 'createdById', 'modifiedById', 'deleted'],
            array_map(static fn ($f) => $f->logicalName, $meta->fields),
        );
        self::assertSame('tax_id', $meta->columnFor('taxId'));
        self::assertSame(FieldVisibility::Standard, $meta->fieldByLogicalName('taxId')?->visibility);
    }

    /**
     * createdAt/modifiedAt NO van en detailFields - la franja fija de
     * auditoría ya los muestra arriba del detalle para toda
     * entidad, repetirlos acá era un duplicado literal (reportado en
     * vivo). Antes de esa franja, este test exigía justo lo contrario.
     */
    public function test_business_fields_are_the_layout_without_the_timestamps_in_detail(): void
    {
        $provider = new DbEntityMetaProvider($this->fakeGateway(
            [['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => false, 'supportsTeamScope' => false]],
            ['ent-1' => [
                ['logicalName' => 'taxId', 'column' => 'tax_id', 'type' => 'string', 'nullable' => true, 'isPersonalData' => false],
            ]],
        ), $this->fakeEnumGateway());

        $layout = $provider->get('Vendor')->layout;

        self::assertSame(['taxId'], $layout->listFields);
        self::assertSame(['taxId'], $layout->detailFields);
    }

    public function test_is_personal_data_survives_the_round_trip(): void
    {
        $provider = new DbEntityMetaProvider($this->fakeGateway(
            [['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => false, 'supportsTeamScope' => false]],
            ['ent-1' => [
                ['logicalName' => 'taxId', 'column' => 'tax_id', 'type' => 'string', 'nullable' => true, 'isPersonalData' => true],
            ]],
        ), $this->fakeEnumGateway());

        self::assertTrue($provider->get('Vendor')->fieldByLogicalName('taxId')?->isPersonalData);
    }

    public function test_table_name_goes_through_table_naming(): void
    {
        $provider = new DbEntityMetaProvider(
            $this->fakeGateway([
                ['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => false, 'supportsTeamScope' => false],
            ]),
            $this->fakeEnumGateway(),
            new TableNaming('acme_'),
        );

        self::assertSame('acme_vendor', $provider->get('Vendor')->table);
    }

    public function test_an_entity_not_marked_ready_never_appears(): void
    {
        // The fake only ever returns what the interface promises - rows
        // with is_ready = false are SchemaGateway's job to filter, not
        // this provider's, so there is nothing to construct one of here.
        // This test documents that expectation instead: an entity simply
        // absent from findReadyEntities() is unknown to the provider.
        $provider = new DbEntityMetaProvider($this->fakeGateway([]), $this->fakeEnumGateway());

        $this->expectException(UnknownEntityException::class);
        $provider->get('Vendor');
    }

    public function test_meta_is_memoised_not_rebuilt_on_every_call(): void
    {
        $provider = new DbEntityMetaProvider($this->fakeGateway([
            ['id' => 'ent-1', 'name' => 'Vendor', 'tableName' => 'vendor', 'supportsOwnScope' => false, 'supportsTeamScope' => false],
        ]), $this->fakeEnumGateway());

        self::assertSame($provider->get('Vendor'), $provider->get('Vendor'));
    }
}
