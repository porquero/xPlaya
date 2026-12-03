<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;

/**
 * The lookup('Entity', {field: value}[, 'other']) function of an expression.
 *
 * Finds the newest record of an entity whose fields equal every filter and
 * returns its id, or the value of one named field when a third argument says
 * so. Nothing found is null. The read goes through DataAccess as the given
 * actor, so the permission engine applies to it like to any other read.
 *
 * Two behaviours, chosen by the caller:
 *
 *  - strict (rules): a typo - an entity or field that does not exist - is an
 *    error, because a rule that quietly reads null decides on a wrong value.
 *  - silent (a field's default expression): any failure is null, because a
 *    default that cannot be computed must not stop a person from saving.
 */
final class RecordLookup
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
    ) {
    }

    /** @return \Closure(string, array<string, mixed>, ?string): mixed */
    public function forActor(UserContext $actor, bool $silent = false): \Closure
    {
        return function (string $entity, array $filters, ?string $field = null) use ($actor, $silent): mixed {
            try {
                if (!$this->entities->has($entity)) {
                    throw new \LogicException(sprintf('lookup(): la entidad "%s" no existe.', $entity));
                }

                $meta = $this->entities->get($entity);
                if ($field !== null && $meta->fieldByLogicalName($field) === null) {
                    throw new \LogicException(sprintf('lookup(): "%s" no es un campo de %s.', $field, $entity));
                }

                $newestFirst = $meta->fieldByLogicalName('createdAt') !== null ? ['createdAt' => 'desc'] : [];
                $rows = $this->dataAccess->list($entity, new QueryCriteria(filters: $filters, orderBy: $newestFirst, limit: 1), $actor)->rows;
            } catch (\Throwable $e) {
                if ($silent) {
                    return null;
                }

                throw $e;
            }

            if (!isset($rows[0]['id'])) {
                return null;
            }

            return $field === null ? (string) $rows[0]['id'] : ($rows[0][$field] ?? null);
        };
    }
}
