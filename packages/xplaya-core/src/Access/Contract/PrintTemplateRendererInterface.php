<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Print\PrintRenderException;
use Xplaya\Core\Access\Print\PrintTemplate;

/**
 * Turns the Twig/HTML parts of a template into a document, inside a closed
 * sandbox: only the tags, filters and properties the print templates are
 * documented to use exist. Nothing a template contains can reach anything
 * else.
 */
interface PrintTemplateRendererInterface
{
    /**
     * @param array<string, mixed> $variables `registro`, `sistema`.
     * @return string A complete HTML document.
     * @throws PrintRenderException
     */
    public function renderDocument(PrintTemplate $template, array $variables): string;

    /**
     * One short text (the file name pattern).
     *
     * @param array<string, mixed> $variables
     * @throws PrintRenderException
     */
    public function renderText(string $source, array $variables): string;

    /**
     * Checks a part of a template without data: syntax and use of anything
     * outside the sandbox.
     *
     * @return list<string> What is wrong, empty when the part is acceptable. Each starts with $partLabel.
     */
    public function validate(string $source, string $partLabel): array;
}
