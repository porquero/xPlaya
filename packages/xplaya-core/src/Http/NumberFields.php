<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;

/**
 * Cómo se muestran los campos Decimal en modo vista (listado, detalle y
 * paneles de registros relacionados): con separador de miles y sin ceros
 * de relleno. El formulario de edición no pasa por aquí - sigue usando el
 * valor crudo en su input numérico.
 *
 * Un Decimal que forma parte de un bundle de moneda (el monto y su
 * calculado, junto a un selector "{base}MonedaId" con entidad fuente
 * Moneda) además lleva "$" delante, en cualquier pantalla.
 */
final class NumberFields
{
    public const MONEY = 'money';
    public const DECIMAL = 'decimal';

    /**
     * @return array<string, 'money'|'decimal'> nombre lógico => cómo mostrarlo
     */
    public static function of(EntityMeta $meta): array
    {
        $fields = [];

        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::Decimal) {
                continue;
            }

            $base = str_ends_with($field->logicalName, 'Convertido')
                ? substr($field->logicalName, 0, -strlen('Convertido'))
                : $field->logicalName;

            $currency = $meta->fieldByLogicalName($base . 'MonedaId');

            $fields[$field->logicalName] = $currency !== null
                && $currency->type === FieldType::Enum
                && $currency->enumSourceEntity === 'Moneda'
                ? self::MONEY
                : self::DECIMAL;
        }

        return $fields;
    }

    /** "50000.00" => "50.000"; "1234.5" => "1.234,50". Un valor no numérico se devuelve tal cual. */
    public static function format(mixed $value, bool $withSymbol = false): string
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return (string) $value;
        }

        $number = (float) $value;
        $hasDecimals = abs($number - round($number)) >= 0.005;
        $text = number_format($number, $hasDecimals ? 2 : 0, ',', '.');

        return $withSymbol ? '$' . $text : $text;
    }
}
