<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Una celda dentro de una fila de DetailLayout: un campo, un separador o un
 * espaciador, con su ancho en doceavos (grid de 12 unidades, igual que las
 * clases col-* de Bootstrap/Tabler) - nunca celdas de ancho fijo, para que
 * un checkbox angosto y un campo de texto ancho puedan convivir en la
 * misma fila sin quedar forzados al mismo tamaño.
 *
 * Una celda de informe dibuja un informe atado al registro (su $name es el
 * id del informe, no un campo): solo la pantalla de detalle la pinta.
 *
 * Un espaciador no tiene ningún contenido, ni siquiera la línea visual del
 * separador - existe solo para que un campo pueda empezar más allá de la
 * columna 0 (por ejemplo, quedar alineado a la derecha de la fila) sin que
 * el editor lo vuelva a pegar contra el borde izquierdo: el árbol solo
 * guarda una LISTA de celdas en orden, nunca la posición horizontal de
 * cada una, así que un hueco antes de una celda tiene que existir como
 * celda propia o esa información se pierde al guardar.
 *
 * $name es null para un separador o un espaciador - un campo siempre lo
 * trae, y es el nombre LOGICO (camelCase), el mismo que
 * EntityMeta::fieldByLogicalName() espera, nunca la columna física.
 *
 * @api
 */
final class DetailLayoutCell
{
    private function __construct(
        public readonly string $type,
        public readonly ?string $name,
        public readonly int $width,
        /** Solo un campo de moneda: su selector de moneda no se muestra (se usa la moneda del sistema). */
        public readonly bool $hideCurrency = false,
        /** Un campo: su etiqueta va a la izquierda del valor en vez de arriba. */
        public readonly bool $labelLeft = false,
    ) {
    }

    public static function field(string $name, int $width, bool $hideCurrency = false, bool $labelLeft = false): self
    {
        return new self('field', $name, $width, $hideCurrency, $labelLeft);
    }

    public static function separator(int $width = 12): self
    {
        return new self('separator', null, $width);
    }

    public static function spacer(int $width): self
    {
        return new self('spacer', null, $width);
    }

    /**
     * A report drawn inside the record. $reportId goes in $name, so that a
     * cell that names something keeps being the only kind that has a name.
     */
    public static function report(string $reportId, int $width): self
    {
        return new self('report', $reportId, $width);
    }

    public function isReport(): bool
    {
        return $this->type === 'report';
    }

    public function isSeparator(): bool
    {
        return $this->type === 'separator';
    }

    public function isSpacer(): bool
    {
        return $this->type === 'spacer';
    }
}
