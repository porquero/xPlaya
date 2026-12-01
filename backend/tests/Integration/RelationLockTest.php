<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Exception\RelationLockedException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Bloqueo de registros relacionados con una dependencia "solo lectura":
 * una relación declarada por un administrador puede ser el destino de la
 * regla, y con la condición cumplida el servidor rechaza agregar, vincular,
 * quitar y modificar sus registros desde el padre.
 *
 * Escenario: un reclamo ("Claim", con estado abierto/cerrado) con líneas
 * (Uno a Muchos, "Line") y etiquetas (Muchos a Muchos, "Tag"). Con el
 * reclamo cerrado, "lines" y "tags" quedan bloqueadas.
 */
final class RelationLockTest extends KernelTestCase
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

        $this->synchronizer->createEntity('Claim', 'claim');
        $this->synchronizer->addField('Claim', 'status', 'status', FieldType::Enum, nullable: true);
        $this->synchronizer->addEnumValue('Claim', 'status', 'open', 'Abierto');
        $this->synchronizer->addEnumValue('Claim', 'status', 'closed', 'Cerrado');
        $this->synchronizer->createEntity('Line', 'line');
        $this->synchronizer->createEntity('Tag', 'tag');
        $this->synchronizer->createRelation('Line', 'Claim', 'claim', 'lines', 'claim_id');
        $this->synchronizer->createManyToManyRelation('Claim', 'tags', 'Tag', 'claims', 'claim_tag');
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

    private function camila(): UserContext
    {
        return new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    private function system(): UserContext
    {
        return self::getContainer()->get(SystemActorProviderInterface::class)->actor();
    }

    /** @return array<int, array<string, mixed>> */
    private function lockWhenClosed(string ...$relations): array
    {
        return array_map(
            static fn (string $relation): array => ['targetField' => $relation, 'effect' => 'readonly', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['closed']],
            $relations,
        );
    }

    private function relatedIds(string $claimId, string $relation): array
    {
        $rows = $this->dataAccess->relate('Claim', $claimId, $relation, new QueryCriteria(limit: 50), $this->camila())->rows;

        return array_map(static fn (array $row): string => (string) $row['id'], $rows);
    }

    public function test_a_relation_can_be_the_target_of_a_read_only_rule(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->lockWhenClosed('lines', 'tags'));

        self::assertCount(2, $this->entities->get('Claim')->fieldDependencies);
    }

    public function test_a_relation_only_accepts_the_read_only_effect(): void
    {
        $this->expectException(\LogicException::class);

        $this->synchronizer->setFieldDependencies('Claim', [
            ['targetField' => 'lines', 'effect' => 'visible', 'controllerField' => 'status', 'operator' => 'equals', 'values' => ['closed']],
        ]);
    }

    public function test_a_target_that_is_neither_a_field_nor_a_relation_is_rejected(): void
    {
        $this->expectException(\LogicException::class);

        $this->synchronizer->setFieldDependencies('Claim', $this->lockWhenClosed('nothing'));
    }

    public function test_a_hardcoded_relation_cannot_be_locked(): void
    {
        $this->expectException(\LogicException::class);

        // Las relaciones de código ya tienen su propia pantalla: aquí, los equipos de un usuario.
        $this->synchronizer->setFieldDependencies('User', [
            ['targetField' => 'teams', 'effect' => 'readonly', 'controllerField' => 'email', 'operator' => 'notEmpty', 'values' => []],
        ]);
    }

    public function test_a_foreign_key_relation_is_locked_for_attach_and_detach_when_the_condition_holds(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->lockWhenClosed('lines'));

        $claim = $this->dataAccess->create('Claim', ['status' => 'open'], $this->camila());
        $line = $this->dataAccess->create('Line', [], $this->camila());

        $this->dataAccess->attachByForeignKey('Claim', $claim, 'lines', $line, $this->camila());
        self::assertSame([$line], $this->relatedIds($claim, 'lines'), 'abierto: se puede vincular');

        $this->dataAccess->update('Claim', $claim, ['status' => 'closed'], $this->camila());
        self::assertSame(['lines'], $this->dataAccess->lockedRelations('Claim', $claim, $this->camila()));

        $other = $this->dataAccess->create('Line', [], $this->camila());
        try {
            $this->dataAccess->attachByForeignKey('Claim', $claim, 'lines', $other, $this->camila());
            self::fail('Se esperaba RelationLockedException al vincular.');
        } catch (RelationLockedException) {
            self::assertSame([$line], $this->relatedIds($claim, 'lines'));
        }

        try {
            $this->dataAccess->detachByForeignKey('Claim', $claim, 'lines', $line, $this->camila());
            self::fail('Se esperaba RelationLockedException al quitar.');
        } catch (RelationLockedException) {
            self::assertSame([$line], $this->relatedIds($claim, 'lines'));
        }

        // Al reabrirlo, vuelve a poder quitarse.
        $this->dataAccess->update('Claim', $claim, ['status' => 'open'], $this->camila());
        $this->dataAccess->detachByForeignKey('Claim', $claim, 'lines', $line, $this->camila());
        self::assertSame([], $this->relatedIds($claim, 'lines'));
    }

    public function test_a_many_to_many_relation_is_locked_for_attach_and_detach(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->lockWhenClosed('tags'));

        $claim = $this->dataAccess->create('Claim', ['status' => 'open'], $this->camila());
        $tag = $this->dataAccess->create('Tag', [], $this->camila());
        $second = $this->dataAccess->create('Tag', [], $this->camila());

        $this->dataAccess->attachManyToMany('Claim', $claim, 'tags', $tag, $this->camila());
        $this->dataAccess->update('Claim', $claim, ['status' => 'closed'], $this->camila());

        try {
            $this->dataAccess->attachManyToMany('Claim', $claim, 'tags', $second, $this->camila());
            self::fail('Se esperaba RelationLockedException al vincular.');
        } catch (RelationLockedException) {
            self::assertSame([$tag], $this->relatedIds($claim, 'tags'));
        }

        try {
            $this->dataAccess->detachManyToMany('Claim', $claim, 'tags', $tag, $this->camila());
            self::fail('Se esperaba RelationLockedException al quitar.');
        } catch (RelationLockedException) {
            self::assertSame([$tag], $this->relatedIds($claim, 'tags'));
        }
    }

    public function test_with_the_condition_not_met_everything_works_as_before(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->lockWhenClosed('lines', 'tags'));

        $claim = $this->dataAccess->create('Claim', ['status' => 'open'], $this->camila());
        $line = $this->dataAccess->create('Line', [], $this->camila());
        $tag = $this->dataAccess->create('Tag', [], $this->camila());

        self::assertSame([], $this->dataAccess->lockedRelations('Claim', $claim, $this->camila()));
        $this->dataAccess->assertRelationUnlocked('Claim', $claim, 'lines', $this->camila());

        $this->dataAccess->attachByForeignKey('Claim', $claim, 'lines', $line, $this->camila());
        $this->dataAccess->attachManyToMany('Claim', $claim, 'tags', $tag, $this->camila());

        self::assertSame([$line], $this->relatedIds($claim, 'lines'));
        self::assertSame([$tag], $this->relatedIds($claim, 'tags'));
    }

    public function test_a_relation_without_a_rule_is_never_locked(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->lockWhenClosed('lines'));

        $claim = $this->dataAccess->create('Claim', ['status' => 'closed'], $this->camila());
        $tag = $this->dataAccess->create('Tag', [], $this->camila());

        $this->dataAccess->attachManyToMany('Claim', $claim, 'tags', $tag, $this->camila());

        self::assertSame([$tag], $this->relatedIds($claim, 'tags'));
    }

    public function test_the_system_actor_is_exempt(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->lockWhenClosed('lines', 'tags'));

        $claim = $this->dataAccess->create('Claim', ['status' => 'closed'], $this->camila());
        $line = $this->dataAccess->create('Line', [], $this->camila());

        self::assertSame([], $this->dataAccess->lockedRelations('Claim', $claim, $this->system()));

        $this->dataAccess->attachByForeignKey('Claim', $claim, 'lines', $line, $this->system());

        self::assertSame([$line], $this->relatedIds($claim, 'lines'));
    }

    public function test_assert_relation_unlocked_throws_for_a_locked_relation(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->lockWhenClosed('lines'));
        $claim = $this->dataAccess->create('Claim', ['status' => 'closed'], $this->camila());

        $this->expectException(RelationLockedException::class);

        $this->dataAccess->assertRelationUnlocked('Claim', $claim, 'lines', $this->camila());
    }

    public function test_deleting_the_relation_removes_the_rules_that_locked_it(): void
    {
        $this->synchronizer->setFieldDependencies('Claim', $this->lockWhenClosed('lines'));

        $this->synchronizer->deleteRelation('Claim', 'lines');

        self::assertSame([], $this->entities->get('Claim')->fieldDependencies);
    }
}
