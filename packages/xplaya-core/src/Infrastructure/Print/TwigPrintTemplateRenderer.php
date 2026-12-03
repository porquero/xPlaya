<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Print;

use Twig\Environment;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Node;
use Twig\Source;
use Twig\Template;
use Twig\Error\Error as TwigError;
use Twig\Error\SyntaxError;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityError;
use Twig\TwigFilter;
use Xplaya\Core\Access\Contract\PrintTemplateRendererInterface;
use Xplaya\Core\Access\Print\PrintException;
use Xplaya\Core\Access\Print\PrintFormatter;
use Xplaya\Core\Access\Print\PrintHtml;
use Xplaya\Core\Access\Print\PrintRenderException;
use Xplaya\Core\Access\Print\PrintTemplate;
use Xplaya\Core\Access\Text\TextOps;

/**
 * Print templates in a Twig sandbox: a closed list of tags (for, if, set) and
 * filters, no functions at all, no way to include another template, HTML
 * escaping always on and no `raw` filter - a value somebody typed into a
 * record can never become markup. Adding a filter means adding it here and to
 * the documentation, reviewed like any other code.
 *
 * Variables that do not exist print empty instead of failing: a field the
 * person printing cannot read is the normal case, not an error.
 */
final class TwigPrintTemplateRenderer implements PrintTemplateRendererInterface
{
    private const TAGS = ['for', 'if', 'set'];

    private const BUILTIN_FILTERS = ['default', 'join', 'length', 'first', 'last', 'sort', 'slice', 'escape', 'e', 'nl2br', 'abs', 'round', 'keys'];

    private const TESTS = ['defined', 'empty', 'null', 'even', 'odd'];

    private const PART_NAMES = ['header' => 'Cabecera', 'body' => 'Cuerpo', 'footer' => 'Pie de página'];

    private ?Environment $twig = null;

    private ?ArrayLoader $loader = null;

    public function renderDocument(PrintTemplate $template, array $variables): string
    {
        $parts = [
            'header' => $template->headerHtml ?? '',
            'body' => $template->body,
            'footer' => $template->footerHtml ?? '',
        ];

        $rendered = [];
        foreach ($parts as $part => $source) {
            $rendered[$part] = trim($source) === '' ? '' : $this->render($source, self::PART_NAMES[$part], $variables);
        }

        return PrintHtml::compose($template, $rendered['header'], $rendered['body'], $rendered['footer']);
    }

    public function renderText(string $source, array $variables): string
    {
        return trim(strip_tags($this->render($source, 'Nombre del archivo', $variables)));
    }

    public function validate(string $source, string $partLabel): array
    {
        if (trim($source) === '') {
            return [];
        }

        // What the sandbox would only notice while printing is looked for in
        // the parsed template, so it is refused when the template is saved.
        try {
            $nodes = $this->environment()->parse($this->environment()->tokenize(new Source($source, $partLabel)));
        } catch (SyntaxError $e) {
            return [sprintf('%s, línea %d: %s', $partLabel, $e->getTemplateLine(), $e->getRawMessage())];
        }
        $issues = $this->forbiddenIn($nodes, $partLabel);
        if ($issues !== []) {
            return $issues;
        }

        try {
            $this->render($source, $partLabel, ['registro' => null, 'sistema' => []]);
        } catch (PrintRenderException $e) {
            if ($e->getPrevious() instanceof SecurityError) {
                return [$e->getMessage()];
            }
        } catch (\Throwable) {
            // Without data a part may fail at run time (a filter that wants a list got nothing): that is not a defect of the template.
        }

        return [];
    }

    /** @return list<string> */
    private function forbiddenIn(Node $node, string $partLabel): array
    {
        $issues = [];
        $tag = $node->getNodeTag();
        if ($tag !== null && !in_array($tag, self::TAGS, true)) {
            $issues[] = sprintf('%s, línea %d: la instrucción «%s» no está permitida en las plantillas.', $partLabel, $node->getTemplateLine(), $tag);
        }
        if ($node instanceof GetAttrExpression && $node->getAttribute('type') === Template::METHOD_CALL) {
            $issues[] = sprintf('%s, línea %d: no se pueden llamar métodos; usa solo campos y filtros.', $partLabel, $node->getTemplateLine());
        }
        foreach ($node as $child) {
            array_push($issues, ...$this->forbiddenIn($child, $partLabel));
        }

        return $issues;
    }

    /** @param array<string, mixed> $variables */
    private function render(string $source, string $label, array $variables): string
    {
        $twig = $this->environment();
        $this->loader->setTemplate($label, $source);

        try {
            return $twig->render($label, $variables);
        } catch (SecurityError $e) {
            throw new PrintRenderException(sprintf('%s: usa algo que las plantillas no permiten (%s).', $label, $e->getRawMessage()), 0, $e);
        } catch (TwigError $e) {
            for ($previous = $e->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
                if ($previous instanceof PrintException) {
                    throw $previous;
                }
            }

            throw new PrintRenderException(sprintf('%s, línea %d: %s', $label, $e->getTemplateLine(), $e->getRawMessage()), 0, $e);
        }
    }

    private function environment(): Environment
    {
        if ($this->twig !== null) {
            return $this->twig;
        }

        $this->loader = new ArrayLoader();
        $twig = new Environment($this->loader, ['autoescape' => 'html', 'strict_variables' => false, 'cache' => false]);

        $filters = $this->filters();
        foreach ($filters as $name => $callable) {
            $twig->addFilter(new TwigFilter($name, $callable));
        }
        $twig->addExtension(new SandboxExtension(
            new PrintSandboxPolicy(self::TAGS, [...self::BUILTIN_FILTERS, ...array_keys($filters)], self::TESTS),
            true,
        ));

        return $this->twig = $twig;
    }

    /** @return array<string, callable> */
    private function filters(): array
    {
        return [
            // Numbers: the format is decided in each template.
            'number' => PrintFormatter::number(...),
            'money' => PrintFormatter::money(...),
            'percent' => PrintFormatter::percent(...),
            'padLeft' => PrintFormatter::padLeft(...),
            'enPalabras' => PrintFormatter::inWords(...),
            'sumBy' => PrintFormatter::sumBy(...),
            // Dates.
            'fecha' => PrintFormatter::date(...),
            'hora' => PrintFormatter::time(...),
            'fechaHora' => PrintFormatter::dateTime(...),
            // Text: the same rules the formulas use.
            'upper' => TextOps::upper(...),
            'lower' => TextOps::lower(...),
            'title' => TextOps::title(...),
            'capitalize' => TextOps::capitalize(...),
            'trim' => TextOps::trim(...),
            'left' => TextOps::left(...),
            'right' => TextOps::right(...),
            'substr' => TextOps::substr(...),
            'word' => TextOps::word(...),
            'truncate' => TextOps::truncate(...),
            'replace' => TextOps::replace(...),
            'alnum' => TextOps::alnum(...),
        ];
    }
}
