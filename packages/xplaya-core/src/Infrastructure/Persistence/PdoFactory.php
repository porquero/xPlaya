<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use PDO;

/**
 * The single point where the DBAL connection is unwrapped into a native
 * PDO handle, so the permission gateway keeps its plain-PDO implementation
 * (verified in docs/05) while the app still has one connection, one pool
 * and one place that configures it.
 *
 * This class is on ConnectionIsolationPass::ALLOWED precisely because it
 * does nothing but hand the handle over - it never issues a query.
 */
final class PdoFactory
{
    public static function fromDbal(Connection $connection): PDO
    {
        $native = $connection->getNativeConnection();

        if (!$native instanceof PDO) {
            throw new \RuntimeException(sprintf(
                'xPlaya needs a PDO-backed DBAL connection; got %s. Check the driver in config/packages/doctrine.yaml.',
                get_debug_type($native),
            ));
        }

        $native->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $native;
    }
}
