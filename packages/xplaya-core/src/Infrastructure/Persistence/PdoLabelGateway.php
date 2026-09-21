<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\LabelAdminGatewayInterface;
use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO implementation, same rationale as PdoPermissionGateway: a
 * small, fixed-shape table with no need for Doctrine DBAL.
 *
 * Per-request memoisation by locale: findAll() is called once per label
 * resolved (Http\Labels calls it once per field/entity/relation
 * name rendered on a page), so without this a single page would run one
 * query per label instead of one per locale actually used. Scoped to one
 * instance, which lives for one request - same lifetime guarantee as
 * PdoPermissionGateway's caches, so it can never go stale relative to a
 * write made in a later request (see LabelResolverInterface's docblock for
 * why that guarantee matters here specifically).
 *
 * Tambien implementa LabelAdminGatewayInterface (upsert()) - la unica
 * escritura sobre esta tabla, usada por SchemaSynchronizer::setLabel().
 * findAll() no invalida $this->cache al escribir a proposito: el mismo
 * request que llama a upsert() nunca necesita releer esa clave en el
 * mismo aliento (SchemaSynchronizer no resuelve etiquetas), y la
 * siguiente request arranca con una instancia nueva.
 */
final class PdoLabelGateway implements LabelGatewayInterface, LabelAdminGatewayInterface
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

    public function upsert(string $id, string $labelKey, string $locale, string $label): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('label')}
                (id, label_key, locale, label, created_at, modified_at, deleted)
             VALUES (:id, :labelKey, :locale, :label, NOW(), NOW(), 0)
             ON DUPLICATE KEY UPDATE label = VALUES(label), deleted = 0, modified_at = NOW()"
        );
        $stmt->execute([
            'id' => $id,
            'labelKey' => $labelKey,
            'locale' => $locale,
            'label' => $label,
        ]);
    }
}
