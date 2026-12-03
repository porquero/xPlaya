<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Pdf;

use Dompdf\Dompdf;
use Dompdf\Options;
use Xplaya\Core\Access\Contract\PdfRendererInterface;
use Xplaya\Core\Access\Print\PrintRenderException;

/**
 * Dompdf with the doors closed: no PHP inside the HTML and no remote
 * resources (an <img src="http://..."> in a template would be a way to make
 * the server fetch any address). Images go inline as data: URIs. The default
 * font is DejaVu Sans, which carries accents and ñ.
 */
final class DompdfRenderer implements PdfRendererInterface
{
    /** Where a template writes the total number of pages (a regular expression). */
    private const PAGE_COUNT_MARKER = '~<span\s+class=(["\'])xp-page-count\1\s*>\s*</span>~i';

    public function __construct(private readonly string $workDirectory)
    {
    }

    public function render(string $html, string $paperSize, string $orientation): string
    {
        if (!is_dir($this->workDirectory) && !@mkdir($this->workDirectory, 0775, true) && !is_dir($this->workDirectory)) {
            throw new PrintRenderException('No se pudo preparar el directorio de trabajo de la impresión.');
        }

        $options = new Options();
        $options->set('isPhpEnabled', false);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('fontCache', $this->workDirectory);
        $options->set('tempDir', $this->workDirectory);
        $options->set('chroot', $this->workDirectory);

        try {
            $dompdf = $this->renderOnce($options, $html, $paperSize, $orientation);

            // Dompdf cannot count pages in CSS, so a document that asks for the
            // total gets a second pass with the number already written in. The
            // total sits in a fixed header or footer, so it cannot change how
            // many pages the body takes.
            if (preg_match(self::PAGE_COUNT_MARKER, $html) === 1) {
                $count = (string) $dompdf->getCanvas()->get_page_count();
                $dompdf = $this->renderOnce($options, (string) preg_replace(self::PAGE_COUNT_MARKER, '<span>' . $count . '</span>', $html), $paperSize, $orientation);
            }

            return (string) $dompdf->output();
        } catch (\Throwable $e) {
            throw new PrintRenderException('No se pudo generar el PDF: ' . $e->getMessage(), 0, $e);
        }
    }

    private function renderOnce(Options $options, string $html, string $paperSize, string $orientation): Dompdf
    {
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper(strtolower($paperSize), $orientation);
        $dompdf->render();

        return $dompdf;
    }
}
