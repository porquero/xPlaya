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
            $dompdf = new Dompdf($options);
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper(strtolower($paperSize), $orientation);
            $dompdf->render();

            return (string) $dompdf->output();
        } catch (\Throwable $e) {
            throw new PrintRenderException('No se pudo generar el PDF: ' . $e->getMessage(), 0, $e);
        }
    }
}
