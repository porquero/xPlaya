<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\PrintTemplateGatewayInterface;
use Xplaya\Core\Access\Contract\PrintTemplateRendererInterface;
use Xplaya\Core\Access\Print\InvalidPrintTemplateException;
use Xplaya\Core\Access\Print\PrintNameChecker;
use Xplaya\Core\Access\Print\PrintTemplate;

/**
 * The only way a print template gets saved. It checks the shape (name, paper,
 * sizes), that the entity exists, that the name is not already taken by
 * another template of the same entity, and that each of the three parts
 * compiles inside the sandbox - so a template with a typo, or one that uses
 * something the sandbox does not offer, is refused when it is saved and not
 * the first time somebody prints.
 *
 * No Symfony imports.
 */
final class PrintTemplateAdministrator
{
    public const MAX_NAME_LENGTH = 150;

    public const MAX_PART_LENGTH = 200000;

    public const MAX_FILE_NAME_PATTERN_LENGTH = 150;

    public const MAX_HEIGHT_MM = 100;

    public function __construct(
        private readonly PrintTemplateGatewayInterface $templates,
        private readonly PrintTemplateRendererInterface $renderer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly IdGeneratorInterface $ids,
    ) {
    }

    /**
     * @return string The id of the new template.
     * @throws InvalidPrintTemplateException Lists every problem found.
     */
    public function create(
        string $entityName,
        string $name,
        ?string $headerHtml,
        string $body,
        ?string $footerHtml,
        string $paperSize,
        string $orientation,
        int $headerHeight,
        int $footerHeight,
        ?string $fileNamePattern,
        bool $isActive = true,
    ): string {
        $template = new PrintTemplate(
            $this->ids->generate(),
            $entityName,
            trim($name),
            $this->nullIfBlank($headerHtml),
            $body,
            $this->nullIfBlank($footerHtml),
            $paperSize,
            $orientation,
            $headerHeight,
            $footerHeight,
            $this->nullIfBlank($fileNamePattern),
            $isActive,
            $this->nextSortOrder($entityName),
        );
        $this->assertValid($template);
        $this->templates->insert($template);

        return $template->id;
    }

    /**
     * The entity never changes: the text of a template refers to the fields of its entity.
     *
     * @throws \LogicException When there is no such template.
     * @throws InvalidPrintTemplateException
     */
    public function update(
        string $id,
        string $name,
        ?string $headerHtml,
        string $body,
        ?string $footerHtml,
        string $paperSize,
        string $orientation,
        int $headerHeight,
        int $footerHeight,
        ?string $fileNamePattern,
        bool $isActive,
    ): void {
        $existing = $this->find($id);
        $template = new PrintTemplate(
            $id,
            $existing->entityName,
            trim($name),
            $this->nullIfBlank($headerHtml),
            $body,
            $this->nullIfBlank($footerHtml),
            $paperSize,
            $orientation,
            $headerHeight,
            $footerHeight,
            $this->nullIfBlank($fileNamePattern),
            $isActive,
            $existing->sortOrder,
        );
        $this->assertValid($template);
        $this->templates->update($template);
    }

    /** @throws \LogicException */
    public function delete(string $id): void
    {
        $this->find($id);
        $this->templates->delete($id);
    }

    /** @throws \LogicException */
    public function find(string $id): PrintTemplate
    {
        return $this->templates->find($id) ?? throw new \LogicException(sprintf('No existe la plantilla de impresión "%s".', $id));
    }

    /** @return list<PrintTemplate> */
    public function all(): array
    {
        return $this->templates->findAll();
    }

    /** @return list<PrintTemplate> The templates a person can pick from on a record of that entity. */
    public function activeFor(string $entityName): array
    {
        return $this->templates->findActiveFor($entityName);
    }

    /**
     * Names the template writes that its entity does not have. A warning, not
     * an error: the template is saved either way.
     *
     * @return list<string>
     */
    public function unknownNames(PrintTemplate $template): array
    {
        $sources = array_values(array_filter(
            [$template->headerHtml, $template->body, $template->footerHtml, $template->fileNamePattern],
            static fn (?string $source): bool => $source !== null,
        ));

        return (new PrintNameChecker($this->entities))->unknownNames($template->entityName, $sources);
    }

    private function assertValid(PrintTemplate $template): void
    {
        $issues = [];

        if (!$this->entities->has($template->entityName)) {
            $issues[] = sprintf('Entidad: "%s" no existe.', $template->entityName);
        }
        if ($template->name === '') {
            $issues[] = 'Nombre: es obligatorio.';
        } elseif (mb_strlen($template->name) > self::MAX_NAME_LENGTH) {
            $issues[] = sprintf('Nombre: máximo %d caracteres.', self::MAX_NAME_LENGTH);
        } else {
            foreach ($this->templates->findAll() as $other) {
                if ($other->id !== $template->id && $other->entityName === $template->entityName && mb_strtolower($other->name) === mb_strtolower($template->name)) {
                    $issues[] = sprintf('Nombre: ya hay otra plantilla "%s" para esta entidad.', $other->name);
                    break;
                }
            }
        }
        if (!in_array($template->paperSize, PrintTemplate::PAPER_SIZES, true)) {
            $issues[] = sprintf('Papel: debe ser uno de %s.', implode(', ', PrintTemplate::PAPER_SIZES));
        }
        if (!in_array($template->orientation, PrintTemplate::ORIENTATIONS, true)) {
            $issues[] = 'Orientación: debe ser vertical u horizontal.';
        }
        foreach (['Alto de la cabecera' => $template->headerHeight, 'Alto del pie de página' => $template->footerHeight] as $label => $height) {
            if ($height < 0 || $height > self::MAX_HEIGHT_MM) {
                $issues[] = sprintf('%s: debe estar entre 0 y %d mm.', $label, self::MAX_HEIGHT_MM);
            }
        }
        if (trim($template->body) === '') {
            $issues[] = 'Cuerpo: es obligatorio.';
        }
        if ($template->fileNamePattern !== null && mb_strlen($template->fileNamePattern) > self::MAX_FILE_NAME_PATTERN_LENGTH) {
            $issues[] = sprintf('Nombre del archivo: máximo %d caracteres.', self::MAX_FILE_NAME_PATTERN_LENGTH);
        }

        $parts = ['Cabecera' => $template->headerHtml, 'Cuerpo' => $template->body, 'Pie de página' => $template->footerHtml, 'Nombre del archivo' => $template->fileNamePattern];
        foreach ($parts as $label => $source) {
            if ($source === null) {
                continue;
            }
            if (mb_strlen($source) > self::MAX_PART_LENGTH) {
                $issues[] = sprintf('%s: máximo %d caracteres.', $label, self::MAX_PART_LENGTH);
                continue;
            }
            array_push($issues, ...$this->renderer->validate($source, $label));
        }

        if ($issues !== []) {
            throw new InvalidPrintTemplateException($issues);
        }
    }

    private function nextSortOrder(string $entityName): int
    {
        $max = 0;
        foreach ($this->templates->findAll() as $template) {
            if ($template->entityName === $entityName) {
                $max = max($max, $template->sortOrder);
            }
        }

        return $max + 1;
    }

    private function nullIfBlank(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : $value;
    }
}
