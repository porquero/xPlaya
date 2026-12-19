<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * El árbol de filas/celdas que gobierna cómo se ven la vista de detalle y
 * el formulario de alta/edición de una entidad - un layout COMPARTIDO
 * entre ambos, nunca dos independientes (misma decisión que ya vale para
 * Layout::$detailFields, que esta clase reemplaza en la práctica sin
 * quitarle nada: $detailFields sigue siendo la fuente del fallback, ver
 * fallbackFrom()).
 *
 * Igual que Layout, esto nunca es una decisión de seguridad: FieldSecurity
 * sigue decidiendo qué campo se oculta, sea cual sea la celda donde
 * aparecería. Por eso esta clase no sabe nada de actores ni de roles -
 * sólo de forma.
 *
 * Se construye siempre YA resuelto - con el fallback trivial aplicado si
 * hace falta - nunca a medias: Twig y EntityFormFields sólo recorren
 * $rows, nunca deciden si hay que sustituir algo por un valor por defecto.
 *
 * EntityMeta::$smallDetailLayout (B041) reusa esta misma clase para el
 * formulario COMPACTO del modal de crear/editar un hijo desde la vista de
 * un padre - misma forma, mismo fromStoredArray()/render, la única
 * diferencia es de dónde sale el fallback (fallbackFromFieldNames() en vez
 * de fallbackFrom(), ver ambas).
 *
 * @api
 */
final class DetailLayout
{
    /** Campos por fila del fallback del detalle/formulario completo. */
    public const DEFAULT_FIELDS_PER_ROW = 3;

    /** Campos por fila del fallback del formulario compacto. */
    public const DEFAULT_SMALL_FIELDS_PER_ROW = 2;

    /** @param array<int, DetailLayoutRow> $rows */
    private function __construct(
        public readonly array $rows,
    ) {
    }

    /**
     * El fallback: filas de DEFAULT_FIELDS_PER_ROW campos, cada celda de
     * 12 / N unidades de ancho - exactamente como se ve una entidad sin
     * ninguna fila en xplaya_entity_layout. Nunca lo arma Twig ni ninguna plantilla; lo
     * arma quien construye el árbol - EntityMeta mismo cuando nadie le pasó
     * uno ya resuelto (ver su constructor), o
     * Schema\CompositeEntityMetaProvider cuando la tabla no tiene fila para
     * esta entidad.
     */
    public static function fallbackFrom(Layout $layout): self
    {
        return self::fallbackFromFieldNames($layout->detailFields, self::DEFAULT_FIELDS_PER_ROW);
    }

    /**
     * Mismo fallback que fallbackFrom() de arriba, pero a partir de una
     * lista de nombres de campo cruda en vez de un Layout completo - lo que
     * EntityMeta necesita para $smallDetailLayout: en el orden que
     * Layout::$smallDetailFields declaró (o el default de
     * EntityMeta::DEFAULT_SMALL_FIELDS, ya filtrado contra los campos
     * reales de la entidad).
     *
     * El ancho de cada celda es siempre 12 / $perRow, haya uno o veinte
     * campos: una última fila incompleta (o una entidad con un solo campo)
     * conserva el ancho de las demás, así las columnas quedan alineadas.
     *
     * @param array<int, string> $fieldNames
     */
    public static function fallbackFromFieldNames(array $fieldNames, int $perRow = 1): self
    {
        $perRow = max(1, min(12, $perRow));
        $width = intdiv(12, $perRow);

        $rows = [];
        foreach (array_chunk($fieldNames, $perRow) as $chunk) {
            $rows[] = new DetailLayoutRow(array_map(
                static fn (string $fieldName): DetailLayoutCell => DetailLayoutCell::field($fieldName, $width),
                $chunk,
            ));
        }

        return new self($rows);
    }

    /**
     * Reconstruye el árbol a partir del JSON ya decodido que guardó
     * Access\Contract\LayoutGatewayInterface::findAll() (o su par B041,
     * SmallDetailLayoutGatewayInterface::findAll()) - la forma exacta que
     * Admin\SchemaSynchronizer::setDetailLayout()/setSmallDetailLayout()
     * validó antes de persistirla, así que acá no se vuelve a validar nada
     * (ancho fuera de 1-12, nombre de campo desconocido, etc. ya no pueden
     * pasar).
     *
     * @param array<int, array{cells: array<int, array{type: string, name?: string, width: int}>}> $tree
     */
    public static function fromStoredArray(array $tree): self
    {
        $rows = [];
        foreach ($tree as $row) {
            $cells = [];
            foreach ((array) ($row['cells'] ?? []) as $cell) {
                $width = (int) ($cell['width'] ?? 12);
                $cells[] = match ($cell['type'] ?? null) {
                    'separator' => DetailLayoutCell::separator($width),
                    'spacer' => DetailLayoutCell::spacer($width),
                    'report' => DetailLayoutCell::report((string) ($cell['name'] ?? ''), $width),
                    default => DetailLayoutCell::field((string) ($cell['name'] ?? ''), $width, ($cell['noCurrency'] ?? false) === true, ($cell['labelLeft'] ?? false) === true),
                };
            }
            $rows[] = new DetailLayoutRow($cells);
        }

        return new self($rows);
    }
}
