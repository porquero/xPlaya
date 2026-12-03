<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\PdfRendererInterface;
use Xplaya\Core\Access\Contract\PrintTemplateGatewayInterface;
use Xplaya\Core\Access\Contract\PrintTemplateRendererInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Text\TextOps;
use Xplaya\Core\Access\UserContext;

/**
 * Prints one record with one template: reads the record as the actor (so a
 * record or field out of reach is simply not there), renders the template and
 * hands the HTML to the PDF engine.
 *
 * The global `print` permission is checked by the caller, which is the
 * boundary that knows the request; what is enforced here is that the record
 * is readable and that the template is an active one of that entity.
 */
final class RecordPrinter
{
    public function __construct(
        private readonly PrintTemplateGatewayInterface $templates,
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly PrintTemplateRendererInterface $renderer,
        private readonly PdfRendererInterface $pdf,
    ) {
    }

    /**
     * @param bool $allowInactive An administrator's preview may print a template that is switched off.
     * @throws PrintTemplateNotFoundException When the template, the entity or the record is not there for this actor.
     * @throws PrintException When the template reaches too far or cannot be rendered.
     */
    public function print(string $templateId, string $entityType, string $recordId, UserContext $actor, bool $allowInactive = false): PrintedDocument
    {
        $template = $this->templates->find($templateId);
        if ($template === null || $template->entityName !== $entityType || (!$template->isActive && !$allowInactive)) {
            throw new PrintTemplateNotFoundException('No existe esa plantilla de impresión para esta entidad.');
        }
        if (!$this->entities->has($entityType)) {
            throw new PrintTemplateNotFoundException('No existe esa entidad.');
        }

        try {
            $row = $this->dataAccess->find($entityType, $recordId, $actor);
        } catch (AccessException) {
            $row = null;
        }
        if ($row === null) {
            throw new PrintTemplateNotFoundException('No existe ese registro, o no tienes acceso a él.');
        }

        $context = new PrintContext($this->dataAccess, $this->entities, $actor);
        $variables = [
            'registro' => $context->record($entityType, $row, 0),
            'sistema' => [
                'ahora' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'usuario' => $this->userName($actor),
                'entidad' => $entityType,
            ],
        ];

        $html = $this->renderer->renderDocument($template, $variables);
        $pdf = $this->pdf->render($html, $template->paperSize, $template->orientation);

        return new PrintedDocument($this->fileName($template, $recordId, $variables), $pdf);
    }

    /** @param array<string, mixed> $variables */
    private function fileName(PrintTemplate $template, string $recordId, array $variables): string
    {
        $base = '';
        if ($template->fileNamePattern !== null && trim($template->fileNamePattern) !== '') {
            try {
                $base = $this->renderer->renderText($template->fileNamePattern, $variables);
            } catch (PrintException) {
                $base = '';
            }
        }
        if (trim($base) === '') {
            $base = $template->name . '-' . $recordId;
        }

        $safe = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', TextOps::ascii($base)), '-.');

        return ($safe === '' ? 'documento' : mb_substr($safe, 0, 120)) . '.pdf';
    }

    private function userName(UserContext $actor): string
    {
        try {
            $user = $this->dataAccess->find('User', $actor->userId, $actor);
        } catch (AccessException) {
            return '';
        }

        return is_array($user) && is_scalar($user['name'] ?? null) ? (string) $user['name'] : '';
    }
}
