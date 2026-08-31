<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Entity;

/**
 * Which fields a list view and a detail view show, and in what order -
 * the "Layout" quarter of Cristian's Clase/Modelo/Layout/i18n proposal
 * (see docs/04). Field order here is display order, not a security
 * decision: a logical name appearing in a layout is still subject to
 * FieldSecurity, so an actor without read access to a field simply never
 * sees it rendered in that slot - the layout does not grant access.
 */
final class Layout
{
    /**
     * @param array<int, string> $listFields Logical field names, in order
     * @param array<int, string> $detailFields Logical field names, in order
     */
    public function __construct(
        public readonly array $listFields,
        public readonly array $detailFields,
    ) {
    }
}
