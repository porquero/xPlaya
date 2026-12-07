<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * Filters/order/pagination requested by the caller for list() or
 * relate(). Always combined with AND alongside the ACL predicate - the
 * caller can never use this to widen its own access.
 *
 * @api
 */
final class QueryCriteria
{
    /**
     * @param array<string, mixed> $filters Field => value. A scalar means
     *        equality; a list of scalars means "one of these values" (an empty
     *        list matches nothing).
     * @param array<string, string> $orderBy Column => 'asc'|'desc'
     * @param ?string $search Termino libre para el cuadro de busqueda de
     *        EntityListPageController - el lenguaje de filtros generico
     *        queda reservado para mas adelante, esto es algo mas
     *        chico y deliberado: DataAccess lo OR-LIKEa contra un conjunto fijo
     *        de campos por defecto ('name', 'description' por ahora), los que
     *        la entidad realmente tenga y este actor pueda leer. Null o vacio
     *        es "sin termino", nunca "coincide con todo".
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly array $orderBy = [],
        public readonly int $limit = 50,
        public readonly int $offset = 0,
        public readonly ?string $search = null,
    ) {
    }
}
