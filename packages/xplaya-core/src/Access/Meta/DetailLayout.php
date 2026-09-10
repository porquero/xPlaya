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
 */
final class DetailLayout
{
    /** @param array<int, DetailLayoutRow> $rows */
    private function __construct(
        public readonly array $rows,
    ) {
    }

    /**
     * El fallback trivial: una columna, un campo por fila, ancho completo -
     * exactamente como se ve una entidad sin ninguna fila en
     * xplaya_entity_layout. Nunca lo arma Twig ni ninguna plantilla; lo
     * arma quien construye el árbol - EntityMeta mismo cuando nadie le pasó
     * uno ya resuelto (ver su constructor), o
     * Schema\CompositeEntityMetaProvider cuando la tabla no tiene fila para
     * esta entidad.
     */
    public static function fallbackFrom(Layout $layout): self
    {
        return new self(array_map(
            static fn (string $fieldName): DetailLayoutRow => new DetailLayoutRow([
                DetailLayoutCell::field($fieldName, 12),
            ]),
            $layout->detailFields,
        ));
    }

    /**
     * Reconstruye el árbol a partir del JSON ya decodido que guardó
     * Access\Contract\LayoutGatewayInterface::findAll() - la forma exacta
     * que Admin\SchemaSynchronizer::setDetailLayout() validó antes de
     * persistirla, así que acá no se vuelve a validar nada (ancho fuera de
     * 1-12, nombre de campo desconocido, etc. ya no pueden pasar).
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
                    default => DetailLayoutCell::field((string) ($cell['name'] ?? ''), $width),
                };
            }
            $rows[] = new DetailLayoutRow($cells);
        }

        return new self($rows);
    }
}
