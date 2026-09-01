<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure;

use Xplaya\Core\Access\Contract\IdGeneratorInterface;

/**
 * Generates application-side record ids, matching EspoCRM's own id shape:
 * a short random string, generated in PHP before the INSERT, never an
 * AUTO_INCREMENT column. This is what keeps ids stable and collision-free
 * across independently-deployed per-tenant instances (the deployment model
 * this whole project is built around) - two instances can never produce
 * the same id for two different records, which an AUTO_INCREMENT integer
 * cannot guarantee.
 *
 * Not cryptographically sensitive - ids are identifiers, not secrets - but
 * random_bytes() is used anyway because it is the standard, always-available
 * source of randomness in PHP 8.2+, with no reason to reach for anything
 * weaker.
 *
 * El motor no la conoce: pide Access\Contract\IdGeneratorInterface y el
 * contenedor pone esta. Cambiar a ULID es registrar otra implementacion.
 */
final class IdGenerator implements IdGeneratorInterface
{
    private const LENGTH = 17;

    // Unambiguous alphabet: no 0/O, 1/l/I - avoids ids that are hard to
    // read aloud or tell apart in a support conversation.
    private const ALPHABET = '23456789abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ';

    public function generate(): string
    {
        $alphabetLength = strlen(self::ALPHABET);
        $bytes = random_bytes(self::LENGTH);

        $id = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $id .= self::ALPHABET[ord($bytes[$i]) % $alphabetLength];
        }

        return $id;
    }
}
