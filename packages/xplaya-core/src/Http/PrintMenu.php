<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Print\PrintTemplate;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\PrintTemplateAdministrator;

/**
 * The templates a person can print a record with, for the "Imprimir" button
 * of the record screens (detail and edit). None unless the role has the
 * global `print` permission. Hiding the button is only comfort:
 * EntityPrintController checks the permission again.
 */
final class PrintMenu
{
    public function __construct(
        private readonly GlobalPermissionResolver $globalPermissions,
        private readonly PrintTemplateAdministrator $printTemplates,
    ) {
    }

    /** @return list<array{id: string, name: string}> */
    public function templatesFor(string $entityType, UserContext $actor): array
    {
        if (!$this->globalPermissions->grants($actor, GlobalPermission::Print)) {
            return [];
        }

        return array_map(
            static fn (PrintTemplate $template): array => ['id' => $template->id, 'name' => $template->name],
            $this->printTemplates->activeFor($entityType),
        );
    }
}
