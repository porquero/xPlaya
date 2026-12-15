<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\FieldSecurityInterface;
use Xplaya\Core\Access\Contract\PermissionGatewayInterface;
use Xplaya\Core\Access\Contract\ScopeResolverInterface;
use Xplaya\Core\Schema\EntityRegistry;
use Xplaya\Core\Security\XplayaVoter;

/**
 * Checks the Symfony wiring itself, which the other tests deliberately do
 * not touch: that the kernel boots, that the engine's services resolve
 * through their interfaces, and that the seven entity definitions arrive via
 * the tagged iterator rather than a hardcoded list.
 *
 * Booting at all is itself an assertion: ConnectionIsolationPass runs during
 * container compilation, so if any service had been wired to the database
 * connection outside the allowlist, this test would fail before its first
 * assertion (see docs/07 §5).
 *
 * The services are reached through the public aliases in
 * config/packages/test/services.yaml. In dev and prod they stay private -
 * and the ones nothing consumes yet are removed outright by the compiler,
 * which is why they cannot simply be fetched by class name here.
 */
final class ContainerWiringTest extends KernelTestCase
{
    public function test_kernel_boots_and_the_engine_is_wired(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        self::assertInstanceOf(ScopeResolverInterface::class, $container->get(ScopeResolverInterface::class));
        self::assertInstanceOf(FieldSecurityInterface::class, $container->get(FieldSecurityInterface::class));
        self::assertInstanceOf(PermissionGatewayInterface::class, $container->get(PermissionGatewayInterface::class));
        self::assertInstanceOf(XplayaVoter::class, $container->get('test.xplaya.voter'));
    }

    public function test_entity_definitions_arrive_through_the_tagged_iterator(): void
    {
        self::bootKernel();

        /** @var EntityRegistry $registry */
        $registry = self::getContainer()->get('test.xplaya.entity_registry');

        // Account and Contact are no longer code-defined entities: they live in
        // the database like any entity an administrator creates, so they reach
        // the engine through the database provider, not through this registry.
        self::assertSame(
            ['User', 'Team', 'Role', 'Task', 'Label', 'RecordActivity'],
            array_keys($registry->all()),
            'The code-defined entities should be collected from tagged services.',
        );
    }
}
