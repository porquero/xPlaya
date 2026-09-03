<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Xplaya\Core\Access\Contract\SchemaLockInterface;

/**
 * Real Symfony Lock (docs/10 §8, CLAUDE.md regla 13 - this is the only
 * class that imports Symfony\Component\Lock). The factory is built in
 * Resources/config/services.yaml on top of Symfony Lock's own PdoStore,
 * pointed at xplaya.pdo directly (never through a DSN string) and at its
 * own table, xplaya_lock_keys - never a business table, so
 * ConnectionIsolationPass has nothing to say about it (see that class's
 * own docblock on Symfony's plumbing being out of its scope).
 *
 * Held locks are tracked here because SchemaLockInterface's contract is
 * acquire/release by resource name, not "hold onto this token" - callers
 * (SchemaSynchronizer) never see a Symfony\Component\Lock\LockInterface.
 */
final class SymfonyLockAdapter implements SchemaLockInterface
{
    /** @var array<string, LockInterface> */
    private array $held = [];

    public function __construct(
        private readonly LockFactory $factory,
    ) {
    }

    public function acquire(string $resource, float $ttlSeconds): bool
    {
        // Positional, not named: autoRelease's exact parameter name is not
        // something I can verify by execution in this sandbox (docs/06,
        // verification note for this phase) - true is createLock()'s own
        // default for that third argument, so passing it positionally
        // carries no risk of a renamed keyword.
        $lock = $this->factory->createLock($resource, $ttlSeconds, true);

        if (!$lock->acquire(false)) {
            return false;
        }

        $this->held[$resource] = $lock;

        return true;
    }

    public function release(string $resource): void
    {
        $lock = $this->held[$resource] ?? null;
        if ($lock === null) {
            return;
        }

        $lock->release();
        unset($this->held[$resource]);
    }
}
