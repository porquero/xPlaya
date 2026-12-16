<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * Linking a record through a relation changed nothing: the field that holds
 * the link is hidden for that record by a field dependency, so the save
 * dropped it. Reported instead of pretending the record was linked.
 *
 * @api
 */
final class RelationLinkNotAppliedException extends AccessException
{
    public function __construct(public readonly string $targetEntity, public readonly string $targetId)
    {
        parent::__construct('No se pudo vincular un registro: el campo de la relación es de solo lectura en él por una dependencia entre campos.');
    }
}
