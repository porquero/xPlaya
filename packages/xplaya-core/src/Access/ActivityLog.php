<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Automation\ActiveRule;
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

    public const MAX_COMMENT_LENGTH = 2000;

    public function __construct(
        private readonly EntityGatewayInterface $gateway,
        private readonly ActivityGatewayInterface $reader,
        private readonly IdGeneratorInterface $ids,
        private readonly TableNaming $naming = new TableNaming(),
        private readonly ?ActiveRule $activeRule = null,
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
            $field = $meta->fieldByColumn($column);
            // Ofrecer o retirar botones de acción por una regla no es una
            // novedad del registro; la respuesta de una persona sí.
            if ($field === null || ($field->matrixActions && $this->activeRule?->id() !== null)) {
                continue;
            }
            $changed[] = $field->logicalName;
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
     * El comentario de una persona sobre un registro. Quien llama debe haber
     * comprobado antes que el actor puede leer el registro.
     *
     * @throws \InvalidArgumentException texto vacío o demasiado largo
     * @throws \LogicException la entidad tiene el historial apagado
     */
    public function recordComment(EntityMeta $meta, string $id, UserContext $actor, string $text): void
    {
        $this->write($meta, $id, ActivityEntry::COMMENT, $actor, body: $this->checkedComment($meta, $text));
    }

    /**
     * El comentario de una regla automática sobre un registro: lleva la regla
     * que lo escribió. Un texto vacío no se escribe (una fórmula puede dar
     * vacío a propósito) y una entidad sin historial lo ignora, porque el
     * interruptor pudo apagarse después de definirse la regla.
     *
     * @throws \InvalidArgumentException texto demasiado largo
     */
    public function recordAutomationComment(EntityMeta $meta, string $id, UserContext $actor, string $text): void
    {
        if (!$meta->recordsHistory || trim($text) === '') {
            return;
        }

        $this->write($meta, $id, ActivityEntry::AUTOMATION_COMMENT, $actor, body: $this->checkedComment($meta, $text));
    }

    private function checkedComment(EntityMeta $meta, string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            throw new \InvalidArgumentException('Escribe un comentario.');
        }
        if (mb_strlen($text) > self::MAX_COMMENT_LENGTH) {
            throw new \InvalidArgumentException(sprintf('El comentario no puede superar los %d caracteres.', self::MAX_COMMENT_LENGTH));
        }
        if (!$meta->recordsHistory) {
            throw new \LogicException(sprintf('"%s" no lleva historial.', $meta->name));
        }

        return $text;
    }

    /** Borra, de forma lógica, un comentario propio. false si no era suyo o ya no existe. */
    public function deleteOwnComment(string $entityType, string $id, string $commentId, UserContext $actor): bool
    {
        return $this->reader->deleteComment($commentId, $entityType, $id, $actor->userId);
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

    /**
     * Entradas de todos los registros (vista global de administración).
     * Quien la usa debe comprobar el acceso de cada una a su registro.
     *
     * @return array<int, ActivityEntry>
     */
    public function search(?string $entityType, ?string $actorUserId, ?string $kind, int $limit, int $offset = 0): array
    {
        $entries = [];
        foreach ($this->reader->search($entityType, $actorUserId, $kind, $limit, $offset) as $row) {
            $decoded = $row['changedFields'] !== null ? json_decode($row['changedFields'], true) : null;
            $entries[] = new ActivityEntry(
                $row['id'],
                $row['kind'],
                $row['actorUserId'],
                $row['ruleId'],
                $row['body'],
                is_array($decoded) ? array_values(array_map('strval', $decoded)) : [],
                $row['createdAt'],
                $row['parentType'],
                $row['parentId'],
            );
        }

        return $entries;
    }

    /** @return array<int, string> */
    public function actorIds(): array
    {
        return $this->reader->actorIds();
    }

    /** @param array<int, string>|null $changedFields */
    private function write(EntityMeta $meta, string $id, string $kind, UserContext $actor, ?array $changedFields = null, ?string $body = null): void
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
            'rule_id' => $this->activeRule?->id(),
            'body' => $body,
            'changed_fields' => $changedFields !== null ? json_encode($changedFields, JSON_UNESCAPED_UNICODE) : null,
        ]);
    }
}
