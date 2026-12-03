<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Automation\ValueComparator;
use Xplaya\Core\Access\Contract\ActivityGatewayInterface;
use Xplaya\Core\Access\Contract\ActivityRecorderInterface;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Historial de actividad de un registro: qué le pasó y quién lo hizo.
 *
 * Escribe por el mismo gateway que DataAccess, así una entrada vive o muere
 * con la transacción del guardado que la origina. Lo que guarda de un cambio
 * son los NOMBRES de los campos, nunca sus valores: un valor podría ser algo
 * que otro rol no puede ver, o un dato personal. Quien muestra la lista
 * filtra esos nombres contra lo que el lector sí puede leer.
 *
 * Esta clase no decide quién puede ver un historial: quien lo pide debe haber
 * comprobado antes, con DataAccess, que el actor puede leer el registro.
 */
final class ActivityLog implements ActivityRecorderInterface
{
    /** Columnas de auditoría que cambian en cada guardado y no cuentan como cambio. */
    private const IGNORED_COLUMNS = ['id', 'modified_at', 'modified_by_id'];

    public function __construct(
        private readonly EntityGatewayInterface $gateway,
        private readonly ActivityGatewayInterface $reader,
        private readonly IdGeneratorInterface $ids,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function recordCreated(EntityMeta $meta, string $id, UserContext $actor): void
    {
        $this->write($meta, $id, ActivityEntry::CREATED, $actor);
    }

    public function recordUpdated(EntityMeta $meta, string $id, array $before, array $changes, UserContext $actor): void
    {
        $changed = [];
        foreach ($changes as $column => $value) {
            if (in_array($column, self::IGNORED_COLUMNS, true)) {
                continue;
            }
            if (ValueComparator::equals($before[$column] ?? null, $value)) {
                continue;
            }
            $logical = $meta->fieldByColumn($column)?->logicalName;
            if ($logical !== null) {
                $changed[] = $logical;
            }
        }

        // Un guardado que no cambió nada real no es una novedad.
        if ($changed === []) {
            return;
        }

        $this->write($meta, $id, ActivityEntry::UPDATED, $actor, changedFields: $changed);
    }

    public function recordDeleted(EntityMeta $meta, string $id, UserContext $actor): void
    {
        $this->write($meta, $id, ActivityEntry::DELETED, $actor);
    }

    /**
     * Las entradas de un registro, de la más nueva a la más antigua. Quien
     * pagina pide una de más que las que va a mostrar: que llegue o no esa de
     * sobra es lo que dice si queda algo por ver.
     *
     * @return array<int, ActivityEntry>
     */
    public function entriesFor(string $entityType, string $id, int $limit, int $offset = 0): array
    {
        $entries = [];
        foreach ($this->reader->findForParent($entityType, $id, $limit, $offset) as $row) {
            $decoded = $row['changedFields'] !== null ? json_decode($row['changedFields'], true) : null;
            $entries[] = new ActivityEntry(
                $row['id'],
                $row['kind'],
                $row['actorUserId'],
                $row['ruleId'],
                $row['body'],
                is_array($decoded) ? array_values(array_map('strval', $decoded)) : [],
                $row['createdAt'],
            );
        }

        return $entries;
    }

    /** @param array<int, string>|null $changedFields */
    private function write(EntityMeta $meta, string $id, string $kind, UserContext $actor, ?array $changedFields = null): void
    {
        if (!$meta->recordsHistory) {
            return;
        }

        $this->gateway->insert($this->naming->physical('record_activity'), [
            'id' => $this->ids->generate(),
            'parent_type' => $meta->name,
            'parent_id' => $id,
            'kind' => $kind,
            'actor_user_id' => $actor->userId,
            'changed_fields' => $changedFields !== null ? json_encode($changedFields, JSON_UNESCAPED_UNICODE) : null,
        ]);
    }
}
