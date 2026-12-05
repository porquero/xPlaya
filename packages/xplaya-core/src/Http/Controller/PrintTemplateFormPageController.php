<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Print\InvalidPrintTemplateException;
use Xplaya\Core\Access\Print\PrintTemplate;
use Xplaya\Core\Admin\PrintTemplateAdministrator;
use Xplaya\Core\Http\Labels;

/**
 * GET/POST /admin/print-templates/new and /admin/print-templates/{id}/edit -
 * one screen for both. Next to the three text areas the screen lists the
 * variables of the entity (fields, and relations marked as "one" or "many")
 * so nobody has to guess a name, and offers a starting template with every
 * field.
 *
 * What the administrator typed is shown again, with every problem found,
 * when the template is refused.
 */
#[AsController]
final class PrintTemplateFormPageController
{
    public function __construct(
        private readonly PrintTemplateAdministrator $templates,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Labels $labels,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/print-templates/new', name: 'xplaya_admin_print_template_new', methods: ['GET', 'POST'], defaults: ['id' => null])]
    #[Route(path: '/admin/print-templates/{id}/edit', name: 'xplaya_admin_print_template_edit', methods: ['GET', 'POST'])]
    #[IsGranted('xplaya.printTemplateManage')]
    public function __invoke(Request $request, ?string $id): Response
    {
        $existing = null;
        if ($id !== null) {
            try {
                $existing = $this->templates->find($id);
            } catch (\LogicException $e) {
                throw new NotFoundHttpException($e->getMessage());
            }
        }

        if (!$request->isMethod('POST')) {
            return $this->render($existing === null ? [
                'name' => '',
                'entityName' => (string) $request->query->get('entity', ''),
                'headerHtml' => '',
                'body' => '',
                'footerHtml' => '',
                'paperSize' => 'A4',
                'orientation' => 'portrait',
                'headerHeight' => '25',
                'footerHeight' => '20',
                'fileNamePattern' => '',
                'isActive' => true,
            ] : $this->formFrom($existing), [], $existing);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_print_template_form', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $form = [
            'name' => (string) $request->request->get('name', ''),
            'entityName' => $existing->entityName ?? (string) $request->request->get('entityName', ''),
            'headerHtml' => (string) $request->request->get('headerHtml', ''),
            'body' => (string) $request->request->get('body', ''),
            'footerHtml' => (string) $request->request->get('footerHtml', ''),
            'paperSize' => (string) $request->request->get('paperSize', ''),
            'orientation' => (string) $request->request->get('orientation', ''),
            'headerHeight' => (string) $request->request->get('headerHeight', ''),
            'footerHeight' => (string) $request->request->get('footerHeight', ''),
            'fileNamePattern' => (string) $request->request->get('fileNamePattern', ''),
            'isActive' => $request->request->getBoolean('isActive'),
        ];

        try {
            if ($existing === null) {
                $newId = $this->templates->create(
                    $form['entityName'], $form['name'], $form['headerHtml'], $form['body'], $form['footerHtml'],
                    $form['paperSize'], $form['orientation'], (int) $form['headerHeight'], (int) $form['footerHeight'],
                    $form['fileNamePattern'], $form['isActive'],
                );
                $request->getSession()->getFlashBag()->add('success', 'Plantilla creada.');
                $this->warnAboutUnknownNames($request, $newId);

                return new RedirectResponse($this->router->generate('xplaya_admin_print_template_edit', ['id' => $newId]));
            }

            $this->templates->update(
                $existing->id, $form['name'], $form['headerHtml'], $form['body'], $form['footerHtml'],
                $form['paperSize'], $form['orientation'], (int) $form['headerHeight'], (int) $form['footerHeight'],
                $form['fileNamePattern'], $form['isActive'],
            );
            $request->getSession()->getFlashBag()->add('success', 'Plantilla guardada.');
            $this->warnAboutUnknownNames($request, $existing->id);

            return new RedirectResponse($this->router->generate('xplaya_admin_print_template_edit', ['id' => $existing->id]));
        } catch (InvalidPrintTemplateException $e) {
            return $this->render($form, $e->issues, $existing, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /** A name the entity does not have prints empty, so it is pointed out when the template is saved. */
    private function warnAboutUnknownNames(Request $request, string $id): void
    {
        $unknown = $this->templates->unknownNames($this->templates->find($id));
        if ($unknown !== []) {
            $request->getSession()->getFlashBag()->add('warning', 'Plantilla guardada, pero revisa estos nombres, que saldrán vacíos al imprimir: ' . implode(' ', $unknown));
        }
    }

    /** @return array<string, mixed> */
    private function formFrom(PrintTemplate $template): array
    {
        return [
            'name' => $template->name,
            'entityName' => $template->entityName,
            'headerHtml' => (string) $template->headerHtml,
            'body' => $template->body,
            'footerHtml' => (string) $template->footerHtml,
            'paperSize' => $template->paperSize,
            'orientation' => $template->orientation,
            'headerHeight' => (string) $template->headerHeight,
            'footerHeight' => (string) $template->footerHeight,
            'fileNamePattern' => (string) $template->fileNamePattern,
            'isActive' => $template->isActive,
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @param list<string> $issues
     */
    private function render(array $form, array $issues, ?PrintTemplate $existing, int $status = Response::HTTP_OK): Response
    {
        $entityNames = $existing !== null ? [$existing->entityName] : array_keys($this->entities->all());
        sort($entityNames, SORT_NATURAL | SORT_FLAG_CASE);

        $variables = [];
        foreach ($entityNames as $entityName) {
            $variables[$entityName] = $this->variablesOf($entityName);
        }

        return new Response($this->twig->render('@XplayaCore/admin/print_templates/form.html.twig', [
            'form' => $form,
            'issues' => $issues,
            'existing' => $existing,
            'entityNames' => $entityNames,
            'variables' => $variables,
            'paperSizes' => PrintTemplate::PAPER_SIZES,
        ]), $status);
    }

    /**
     * What a template can write for this entity: its fields (with their
     * label) and its relations, "one" when `registro.x` is a record and
     * "many" when it is a list to loop over; plus a starting template.
     *
     * @return array{fields: list<array{name: string, label: string}>, one: list<array{name: string, target: string}>, many: list<array{name: string, target: string}>, starter: string}
     */
    private function variablesOf(string $entityName): array
    {
        $meta = $this->entities->get($entityName);

        $fields = [];
        foreach ($meta->fields as $field) {
            if (in_array($field->visibility->value, ['internal', 'deprecated'], true)) {
                continue;
            }
            $fields[] = ['name' => $field->logicalName, 'label' => $this->labels->field($entityName, $field->logicalName)];
        }

        $one = [];
        $many = [];
        foreach ($meta->relations as $relation) {
            $item = ['name' => $relation->name, 'target' => $relation->targetEntity];
            match ($relation->type) {
                RelationType::BelongsTo, RelationType::HasOne => $one[] = $item,
                RelationType::HasMany, RelationType::ManyToMany, RelationType::PolymorphicChildren => $many[] = $item,
                default => null,
            };
        }

        $starterFields = [];
        foreach ($meta->layout->detailFields as $name) {
            $definition = $meta->fieldByLogicalName($name);
            $starterFields[] = [
                'name' => $name,
                'label' => $this->labels->field($entityName, $name),
                'isLongText' => $definition !== null && $definition->type === FieldType::Text,
            ];
        }
        $starter = self::starterFor($this->labels->entity($entityName), $starterFields);

        return ['fields' => $fields, 'one' => $one, 'many' => $many, 'starter' => $starter];
    }

    /**
     * The starting template of a new print template: a header with the entity
     * name and the creation date, the short fields in a four-column grid
     * (label small above, value below, the first field in bold) and each long
     * text as a full-width block below. Lines and text only, no fills, so it
     * prints cheaply. Labels are escaped here; values are written as
     * `{{ ... }}`, which the template engine escapes.
     *
     * @param list<array{name: string, label: string, isLongText: bool}> $fields
     */
    public static function starterFor(string $entityLabel, array $fields): string
    {
        $label = 'font-size:7.5pt; text-transform:uppercase; letter-spacing:1px; color:#6b7280';
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES);

        $html = "<div style=\"font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif; color:#1f2937; font-size:10pt; line-height:1.35\">\n"
            . "  <table width=\"100%\" cellpadding=\"0\" style=\"border-collapse:collapse; border-bottom:2px solid #1f2937; margin-bottom:10px\">\n"
            . "    <tr>\n"
            . '      <td style="padding-bottom:6px; font-size:15pt; font-weight:700">' . $escape($entityLabel) . "</td>\n"
            . "      <td style=\"padding-bottom:6px; text-align:right; color:#6b7280; font-size:9pt\">{{ registro.createdAt }}</td>\n"
            . "    </tr>\n"
            . "  </table>\n";

        $short = array_values(array_filter($fields, static fn (array $f): bool => !$f['isLongText']));
        $long = array_values(array_filter($fields, static fn (array $f): bool => $f['isLongText']));

        if ($short !== []) {
            $html .= "  <table width=\"100%\" cellpadding=\"0\" style=\"border-collapse:collapse; margin-bottom:10px\">\n";
            foreach (array_chunk($short, 4) as $rowIndex => $row) {
                $html .= "    <tr>\n";
                for ($column = 0; $column < 4; $column++) {
                    $padding = $column === 3 ? '0 0 6px 0' : '0 8px 6px 0';
                    if (!isset($row[$column])) {
                        $html .= "      <td style=\"width:25%; padding:{$padding}\"></td>\n";
                        continue;
                    }
                    $field = $row[$column];
                    $bold = $rowIndex === 0 && $column === 0 ? ' style="font-weight:600"' : '';
                    $html .= "      <td style=\"width:25%; padding:{$padding}; vertical-align:top\">\n"
                        . "        <div style=\"{$label}\">" . $escape($field['label']) . "</div>\n"
                        . "        <div{$bold}>{{ registro.{$field['name']} }}</div>\n"
                        . "      </td>\n";
                }
                $html .= "    </tr>\n";
            }
            $html .= "  </table>\n";
        }

        foreach ($long as $field) {
            $html .= "  <div style=\"border-top:1px solid #d1d5db; padding-top:6px; margin-bottom:6px\">\n"
                . "    <div style=\"{$label}; margin-bottom:2px\">" . $escape($field['label']) . "</div>\n"
                . "    <div style=\"white-space:pre-line\">{{ registro.{$field['name']} }}</div>\n"
                . "  </div>\n";
        }

        return $html . "</div>\n";
    }
}
