<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Connector\OutboundCall;
use Xplaya\Core\Access\Connector\OutboundCallRow;
use Xplaya\Core\Access\Contract\OutboundCallGatewayInterface;

/**
 * What an administrator can do with the outgoing queue: look at it, send a
 * failed or dropped call again, give up one that is still waiting, and empty
 * the content of old finished calls. It never edits a call, and it never
 * deletes one: a line stays as the record that the call happened.
 *
 * No Symfony imports.
 */
final class OutboundCallAdministrator
{
    public const PAGE_SIZE = 50;

    public const DEFAULT_RETENTION_DAYS = 90;

    public const STATUSES = [OutboundCall::PENDING, OutboundCall::SENDING, OutboundCall::FAILED, OutboundCall::DEAD, OutboundCall::DONE];

    public function __construct(private readonly OutboundCallGatewayInterface $calls)
    {
    }

    /**
     * One page and whether there is another. An unknown status filter shows everything.
     *
     * @return array{rows: list<OutboundCallRow>, hasMore: bool}
     */
    public function page(?string $status, ?string $connectorId, int $page): array
    {
        $status = in_array($status, self::STATUSES, true) ? $status : null;
        $found = $this->calls->search($status, $connectorId !== '' ? $connectorId : null, self::PAGE_SIZE + 1, (max(1, $page) - 1) * self::PAGE_SIZE);

        return ['rows' => array_slice($found, 0, self::PAGE_SIZE), 'hasMore' => count($found) > self::PAGE_SIZE];
    }

    /** @throws \LogicException when the call is not in a state that can be sent again, or its content was already emptied */
    public function retry(string $id): void
    {
        if (!$this->calls->requeue($id)) {
            throw new \LogicException('Esta llamada no se puede reenviar: ya está en cola, ya se envió, o su contenido ya se vació por antigüedad.');
        }
    }

    /** @throws \LogicException when the call is not waiting */
    public function discard(string $id): void
    {
        if (!$this->calls->discard($id, 'Descartada por un administrador.')) {
            throw new \LogicException('Solo se puede descartar una llamada que esté pendiente o esperando un reintento.');
        }
    }

    /** @return int calls emptied */
    public function purge(int $olderThanDays = self::DEFAULT_RETENTION_DAYS): int
    {
        if ($olderThanDays < 1) {
            throw new \InvalidArgumentException('La retención mínima es de 1 día.');
        }

        return $this->calls->purgeContent($olderThanDays);
    }
}
