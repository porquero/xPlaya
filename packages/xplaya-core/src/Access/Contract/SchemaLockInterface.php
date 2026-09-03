<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * A short-lived, cross-process lock guarding schema operations on this
 * instance (docs/10 §6 "concurrencia entre instancias" - bounded to
 * *within* one instance, since deployment is one database per client, so
 * nothing distributed is needed). The real implementation, in
 * Infrastructure/, wraps Symfony Lock (LockFactory + a PDO-backed store) -
 * this interface exists so Admin\SchemaSynchronizer never imports
 * Symfony\Component\Lock directly (CLAUDE.md regla 13).
 */
interface SchemaLockInterface
{
    /** @return bool false if another schema operation already holds the lock. */
    public function acquire(string $resource, float $ttlSeconds): bool;

    public function release(string $resource): void;
}
