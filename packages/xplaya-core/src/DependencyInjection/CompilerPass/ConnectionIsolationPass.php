<?php

declare(strict_types=1);

namespace Xplaya\Core\DependencyInjection\CompilerPass;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Makes "every read and write goes through DataAccess" a compile-time fact
 * instead of a rule in a document (docs/00, docs/07 §5).
 *
 * We chose DBAL over Doctrine ORM, which means we gave up the ORM's
 * SQLFilter as a structural guarantee. This pass buys that guarantee back
 * from the other side: the database connection - and the raw PDO derived
 * from it - may only be injected into an explicit allowlist of services.
 * Wire it anywhere else and the container refuses to compile; the app does
 * not boot, no one reviews a pull request too fast, and nothing reaches
 * production able to query around the permission engine.
 *
 * Adding a service here is a deliberate, visible act. That is the point.
 */
final class ConnectionIsolationPass implements CompilerPassInterface
{
    /**
     * Services allowed to receive a database connection, and why.
     *
     * @var array<string, string>
     */
    private const ALLOWED = [
        // Derives the native PDO handle from the DBAL connection. Hands it
        // out only to the services below - it never queries anything itself.
        'Xplaya\Core\Infrastructure\Persistence\PdoFactory'
            => 'connection -> PDO adapter',

        // Reads the permission engine's own three tables (role_permission,
        // role_permission_field, entity_team) with fixed queries.
        'Xplaya\Core\Infrastructure\Persistence\PdoPermissionGateway'
            => 'permission engine gateway',
    ];

    /** Service ids that represent a database handle. */
    private const CONNECTION_IDS = [
        'doctrine.dbal.default_connection',
        'Doctrine\DBAL\Connection',
        'xplaya.pdo',
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (isset(self::ALLOWED[$id])) {
                continue;
            }

            $offending = $this->connectionReferencedBy($definition);
            if ($offending === null) {
                continue;
            }

            throw new \LogicException(sprintf(
                'Service "%s" receives the database connection ("%s"), which is not allowed. '
                . 'Every read and write must go through DataAccess so that the permission engine '
                . 'cannot be bypassed (see docs/07 §5). If this service genuinely belongs at the '
                . 'persistence boundary, add it to %s::ALLOWED with a one-line justification.',
                $id,
                $offending,
                self::class,
            ));
        }
    }

    private function connectionReferencedBy(Definition $definition): ?string
    {
        $arguments = [...$definition->getArguments(), ...array_values($definition->getProperties())];

        foreach ($definition->getMethodCalls() as [, $callArguments]) {
            $arguments = [...$arguments, ...$callArguments];
        }

        foreach ($arguments as $argument) {
            if ($argument instanceof Reference && in_array((string) $argument, self::CONNECTION_IDS, true)) {
                return (string) $argument;
            }
        }

        return null;
    }
}
