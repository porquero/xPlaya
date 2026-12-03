<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\PrintTemplateGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\Print\PrintTemplate;

/** Plain PDO over xplaya_print_template: a small fixed-shape table with no row ACL, written only through PrintTemplateAdministrator. */
final class PdoPrintTemplateGateway implements PrintTemplateGatewayInterface
{
    private const COLUMNS = 'id, entity_name, name, header_html, body, footer_html, paper_size, orientation, header_height, footer_height, file_name_pattern, is_active, sort_order';

    private const ORDER = 'sort_order ASC, name ASC, id ASC';

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function insert(PrintTemplate $template): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->table()}
                (id, entity_name, name, header_html, body, footer_html, paper_size, orientation, header_height, footer_height, file_name_pattern, is_active, sort_order, created_at, modified_at, deleted)
             VALUES (:id, :entityName, :name, :headerHtml, :body, :footerHtml, :paperSize, :orientation, :headerHeight, :footerHeight, :fileNamePattern, :isActive, :sortOrder, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $template->id,
            'entityName' => $template->entityName,
            ...$this->values($template),
        ]);
    }

    public function update(PrintTemplate $template): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()}
             SET name = :name, header_html = :headerHtml, body = :body, footer_html = :footerHtml, paper_size = :paperSize,
                 orientation = :orientation, header_height = :headerHeight, footer_height = :footerHeight,
                 file_name_pattern = :fileNamePattern, is_active = :isActive, sort_order = :sortOrder, modified_at = NOW()
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $template->id, ...$this->values($template)]);
    }

    public function delete(string $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE {$this->table()} SET deleted = 1, modified_at = NOW() WHERE id = :id");
        $stmt->execute(['id' => $id]);
    }

    public function find(string $id): ?PrintTemplate
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE deleted = 0 ORDER BY entity_name ASC, " . self::ORDER);

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findActiveFor(string $entityName): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE deleted = 0 AND is_active = 1 AND entity_name = :entityName ORDER BY " . self::ORDER
        );
        $stmt->execute(['entityName' => $entityName]);

        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed> */
    private function values(PrintTemplate $template): array
    {
        return [
            'name' => $template->name,
            'headerHtml' => $template->headerHtml,
            'body' => $template->body,
            'footerHtml' => $template->footerHtml,
            'paperSize' => $template->paperSize,
            'orientation' => $template->orientation,
            'headerHeight' => $template->headerHeight,
            'footerHeight' => $template->footerHeight,
            'fileNamePattern' => $template->fileNamePattern,
            'isActive' => (int) $template->isActive,
            'sortOrder' => $template->sortOrder,
        ];
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): PrintTemplate
    {
        return new PrintTemplate(
            (string) $row['id'],
            (string) $row['entity_name'],
            (string) $row['name'],
            $row['header_html'] === null ? null : (string) $row['header_html'],
            (string) $row['body'],
            $row['footer_html'] === null ? null : (string) $row['footer_html'],
            (string) $row['paper_size'],
            (string) $row['orientation'],
            (int) $row['header_height'],
            (int) $row['footer_height'],
            $row['file_name_pattern'] === null ? null : (string) $row['file_name_pattern'],
            (bool) $row['is_active'],
            (int) $row['sort_order'],
        );
    }

    private function table(): string
    {
        return $this->naming->physical('print_template');
    }
}
