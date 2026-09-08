<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Narrow read-only port onto xplaya_label (docs/27) - the same shape as
 * PermissionGatewayInterface: a small, simply-keyed table, read whole per
 * locale rather than row by row, so a plain PDO implementation is enough
 * and Doctrine DBAL buys nothing here either. See docs/05.
 *
 * Deliberately bypasses the generic entity engine (DataAccess/ACL) even
 * though Label is also a normal CRUD entity (Schema\Definition\LabelDefinition,
 * for the administration screens) - resolving a label happens on every
 * request, for actors who may not even have read access to the Label
 * entity themselves (docs/22's Role administration screen is the same
 * split: a gateway for the engine's own bootstrapping reads, separate from
 * the ACL-checked path a human uses to edit the catalogue).
 */
interface LabelGatewayInterface
{
    /**
     * Every non-deleted label for one locale, as label_key => label.
     *
     * @return array<string, string>
     */
    public function findAll(string $locale): array;
}
