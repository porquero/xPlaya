<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Color opcional de un valor de Lista: uno de cinco predefinidos o uno
 * personalizado en hexadecimal '#RRGGBB'. Es solo presentación.
 *
 * @api
 */
final class EnumColor
{
    /** @var array<string, string> hex => nombre visible */
    /** Color de un valor que ya no está en el catálogo. */
    public const GRAY = '#667382';

    public const PRESETS = [
        '#4299e1' => 'Azul',
        '#2fb344' => 'Verde',
        '#f59f00' => 'Amarillo',
        '#d63939' => 'Rojo',
        '#667382' => 'Gris',
    ];

    /** Normaliza ('' / null => null, minúsculas) o rechaza un hex inválido. */
    public static function normalize(?string $color): ?string
    {
        $color = strtolower(trim((string) $color));
        if ($color === '') {
            return null;
        }

        if (preg_match('/^#[0-9a-f]{6}$/', $color) !== 1) {
            throw new \InvalidArgumentException('El color debe estar en formato hexadecimal, p. ej. #1a73e8.');
        }

        return $color;
    }

    /** Texto legible (blanco/negro) sobre el color de fondo dado. */
    public static function textColorFor(string $hex): string
    {
        $r = hexdec(substr($hex, 1, 2));
        $g = hexdec(substr($hex, 3, 2));
        $b = hexdec(substr($hex, 5, 2));

        return (($r * 299 + $g * 587 + $b * 114) / 1000) > 150 ? '#1f2937' : '#ffffff';
    }
}
