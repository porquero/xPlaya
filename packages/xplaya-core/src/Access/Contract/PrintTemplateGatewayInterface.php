<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Print\PrintTemplate;

/**
 * Storage of print templates (xplaya_print_template). Configuration read by
 * the printing screens and written only through PrintTemplateAdministrator:
 * a small table with no row ACL.
 */
interface PrintTemplateGatewayInterface
{
    public function insert(PrintTemplate $template): void;

    /** The entity of a template never changes: its text refers to the fields of that entity. */
    public function update(PrintTemplate $template): void;

    /** Soft delete. */
    public function delete(string $id): void;

    public function find(string $id): ?PrintTemplate;

    /** @return list<PrintTemplate> Every template, by entity and then by order. */
    public function findAll(): array;

    /** @return list<PrintTemplate> The active templates of one entity, in order. */
    public function findActiveFor(string $entityName): array;
}
