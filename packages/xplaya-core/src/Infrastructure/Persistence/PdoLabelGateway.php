<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO implementation, same rationale as PdoPermissionGateway: a
 * small, fixed-shape table with no need for Doctrine DBAL (docs/05).
 *
 * Per-request memoisation by locale: findAll() is called once per label
 * resolved (docs/27's Http\Labels calls it once per field/entity/relation
 * name rendered on a page), so without this a single page would run one
 * query per label instead of one per locale actually used. Scoped to one
 * instance, which lives for one request - same lifetime guarantee as
 * PdoPermissionGateway's caches, so it can never go stale relative to a
 * write made in a later request (see LabelResolverInterface's docblock for
 * why that guarantee matters here specifically).
 */
final class PdoLabelGateway implements LabelGatewayInterface
{
    /** @var array<string, array<string, string>> */
    private array $cache = [];

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findAll(string $locale): array
    {
        if (isset($this->cache[$locale])) {
            return $this->cache[$locale];
        }

        $stmt = $this->pdo->prepare(
            "SELECT label_key, label
             FROM {$this->naming->physical('label')}
             WHERE locale = :locale
               AND deleted = 0"
        );
        $stmt->execute(['locale' => $locale]);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[$row['label_key']] = $row['label'];
        }

        return $this->cache[$locale] = $rows;
    }
}
