<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Xplaya\Core\DependencyInjection\CompilerPass\ConnectionIsolationPass;

/**
 * The rule "nothing but the persistence boundary holds a database handle"
 * is only worth having if the pass that enforces it is itself correct - a
 * pass that is too strict blocks the boot for the wrong reason, one that is
 * too loose lets the guarantee rot silently. Both directions are asserted
 * here so neither failure needs a round trip through a running app.
 */
final class ConnectionIsolationPassTest extends TestCase
{
    private function containerWithConnection(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setDefinition('doctrine.dbal.default_connection', new Definition(\stdClass::class));
        $container->setAlias('Doctrine\DBAL\Connection', 'doctrine.dbal.default_connection');

        return $container;
    }

    public function test_our_own_service_may_not_receive_the_connection(): void
    {
        $container = $this->containerWithConnection();
        $container->setDefinition(
            'App\Custom\Reporting\DirectQueryService',
            (new Definition('App\Custom\Reporting\DirectQueryService'))
                ->addArgument(new Reference('doctrine.dbal.default_connection')),
        );

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/DirectQueryService.*not allowed/s');

        (new ConnectionIsolationPass())->process($container);
    }

    public function test_the_connection_cannot_be_smuggled_through_a_nested_argument(): void
    {
        $container = $this->containerWithConnection();
        $container->setDefinition(
            'App\Custom\Reporting\SneakyService',
            (new Definition('App\Custom\Reporting\SneakyService'))
                ->addArgument(new IteratorArgument([new Reference('Doctrine\DBAL\Connection')])),
        );

        $this->expectException(\LogicException::class);

        (new ConnectionIsolationPass())->process($container);
    }

    public function test_the_allowlisted_persistence_boundary_is_left_alone(): void
    {
        $container = $this->containerWithConnection();
        $container->setDefinition(
            'xplaya.pdo',
            (new Definition(\PDO::class))
                ->addArgument(new Reference('doctrine.dbal.default_connection')),
        );
        $container->setDefinition(
            'Xplaya\Core\Infrastructure\Persistence\PdoPermissionGateway',
            (new Definition('Xplaya\Core\Infrastructure\Persistence\PdoPermissionGateway'))
                ->addArgument(new Reference('xplaya.pdo')),
        );

        (new ConnectionIsolationPass())->process($container);

        $this->addToAssertionCount(1); // no exception: the boundary compiles
    }

    public function test_the_service_credential_gateway_is_also_allowlisted(): void
    {
        // Added alongside docs/12: resolving a bearer token happens before
        // a UserContext exists, so it cannot go through DataAccess either -
        // the same exception PdoPermissionGateway already has, for the
        // same reason.
        $container = $this->containerWithConnection();
        $container->setDefinition(
            'xplaya.pdo',
            (new Definition(\PDO::class))
                ->addArgument(new Reference('doctrine.dbal.default_connection')),
        );
        $container->setDefinition(
            'Xplaya\Core\Infrastructure\Persistence\ServiceCredentialGateway',
            (new Definition('Xplaya\Core\Infrastructure\Persistence\ServiceCredentialGateway'))
                ->addArgument(new Reference('xplaya.pdo')),
        );

        (new ConnectionIsolationPass())->process($container);

        $this->addToAssertionCount(1);
    }

    public function test_the_schema_gateway_is_also_allowlisted(): void
    {
        // Added alongside docs/10 §7: entity_definition/field_definition
        // and the DDL that materialises them are bootstrapping data
        // DataAccess itself depends on to know a table's shape, so this
        // cannot go through DataAccess either - same exception as
        // ServiceCredentialGateway and PdoPermissionGateway, same reason.
        $container = $this->containerWithConnection();
        $container->setDefinition(
            'xplaya.pdo',
            (new Definition(\PDO::class))
                ->addArgument(new Reference('doctrine.dbal.default_connection')),
        );
        $container->setDefinition(
            'Xplaya\Core\Infrastructure\Persistence\SchemaGateway',
            (new Definition('Xplaya\Core\Infrastructure\Persistence\SchemaGateway'))
                ->addArgument(new Reference('xplaya.pdo')),
        );

        (new ConnectionIsolationPass())->process($container);

        $this->addToAssertionCount(1);
    }

    public function test_third_party_plumbing_is_not_policed(): void
    {
        // DoctrineBundle's own services hold the connection by definition.
        // Policing them would mean an allowlist that grows with every
        // release and guards nothing of ours.
        $container = $this->containerWithConnection();
        $container->setDefinition(
            'doctrine.dbal.default_schema_manager',
            (new Definition('Doctrine\DBAL\Schema\AbstractSchemaManager'))
                ->addArgument(new Reference('doctrine.dbal.default_connection')),
        );

        (new ConnectionIsolationPass())->process($container);

        $this->addToAssertionCount(1);
    }

    public function test_a_service_that_never_asks_for_the_connection_passes(): void
    {
        $container = $this->containerWithConnection();
        $container->setDefinition(
            'Xplaya\Core\Access\ScopeResolver',
            (new Definition('Xplaya\Core\Access\ScopeResolver'))
                ->addArgument(new Reference('Xplaya\Core\Access\Contract\PermissionGatewayInterface')),
        );

        (new ConnectionIsolationPass())->process($container);

        $this->addToAssertionCount(1);
    }
}
