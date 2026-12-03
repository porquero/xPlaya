<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;

/**
 * What one printout shares between all its records: who is printing, how
 * far a template may reach and what it has already loaded. Every read goes
 * through DataAccess with the actor, so a printout never shows more than the
 * screen does.
 *
 * Limits (a badly written template must not bring the server down): at most
 * MAX_DEPTH hops through relations ("registro.cliente.pais.region" is 3),
 * and at most MAX_ROWS related rows in total. Past either the printout fails
 * with a clear message - it is never printed incomplete in silence. A record
 * loaded once is reused for the rest of the printout (the same client on
 * every line costs one query).
 */
final class PrintContext
{
    public const MAX_DEPTH = 3;

    public const MAX_ROWS = 500;

    /** @var array<string, PrintRecord> */
    private array $records = [];

    private int $rowsLeft = self::MAX_ROWS;

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        public readonly UserContext $actor,
    ) {
    }

    /** @param array<string, mixed> $row */
    public function record(string $type, array $row, int $depth): PrintRecord
    {
        $id = isset($row['id']) && is_scalar($row['id']) ? (string) $row['id'] : null;
        if ($id === null) {
            return new PrintRecord($type, $this->entities->get($type), $row, $this, $depth);
        }

        $key = $type . '|' . $id;

        return $this->records[$key] ??= new PrintRecord($type, $this->entities->get($type), $row, $this, $depth);
    }

    public function find(string $type, string $id, int $depth): ?PrintRecord
    {
        $this->assertDepth($depth);
        if (!$this->entities->has($type)) {
            return null;
        }

        $key = $type . '|' . $id;
        if (isset($this->records[$key])) {
            return $this->records[$key];
        }

        try {
            $row = $this->dataAccess->find($type, $id, $this->actor);
        } catch (AccessException) {
            return null;
        }

        return $row === null ? null : $this->record($type, $row, $depth);
    }

    /**
     * @return list<PrintRecord> The related records the actor can read; none when the relation is out of reach.
     */
    public function related(string $type, string $id, string $relationName, string $targetType, int $depth): array
    {
        $this->assertDepth($depth);

        try {
            $result = $this->dataAccess->relate($type, $id, $relationName, new QueryCriteria(orderBy: ['createdAt' => 'asc'], limit: max($this->rowsLeft, 1)), $this->actor);
        } catch (AccessException) {
            return [];
        }

        if ($result->total > $this->rowsLeft) {
            throw new PrintLimitExceededException(sprintf(
                'La relación "%s" de %s tiene %d registros y a la plantilla le quedan %d de los %d que se pueden recorrer en una impresión.',
                $relationName,
                $type,
                $result->total,
                $this->rowsLeft,
                self::MAX_ROWS,
            ));
        }

        $this->rowsLeft -= count($result->rows);

        return array_map(fn (array $row): PrintRecord => $this->record($targetType, $row, $depth), $result->rows);
    }

    public function meta(string $type): EntityMeta
    {
        return $this->entities->get($type);
    }

    /** Label of a record for a Lista field that takes its options from an entity: its first list column. */
    public function labelOf(string $type, string $id, int $depth): ?string
    {
        $record = $this->find($type, $id, $depth);

        return $record === null ? null : (string) $record;
    }

    private function assertDepth(int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new PrintLimitExceededException(sprintf('La plantilla encadena más de %d relaciones seguidas; el máximo es %d.', self::MAX_DEPTH, self::MAX_DEPTH));
        }
    }
}
