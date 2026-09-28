<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Cómo se muestra un valor de hora en listado/detalle (B045) - mismo
 * criterio que DateDisplayFormat: un valor GLOBAL (`/admin/settings`,
 * Admin\SystemSettingsAdministrator::getTimeFormat()), aplica a todo
 * `FieldType::Time`/`DateTime` de cualquier entidad, nunca configurable
 * por campo.
 *
 * `render()` recibe el valor CRUDO que MySQL/MariaDB entrega para una
 * columna TIME ('HH:MM:SS') y nunca revienta ante algo que no calce -
 * devuelve el valor tal cual llegó, mismo criterio que
 * DateDisplayFormat::render().
 */
enum TimeDisplayFormat: string
{
    case H24 = '24h';
    case H12 = '12h';

    /** Etiqueta para el <select> de "/admin/settings". */
    public function label(): string
    {
        return match ($this) {
            self::H24 => '24 horas (14:30)',
            self::H12 => '12 horas (2:30 p. m.)',
        };
    }

    /** $isoTime: 'HH:MM:SS' (o 'HH:MM'). Cualquier otra forma se devuelve sin tocar. */
    public function render(?string $isoTime): ?string
    {
        if ($isoTime === null) {
            return null;
        }

        $parts = explode(':', $isoTime);
        if (count($parts) < 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            return $isoTime;
        }

        $hour = (int) $parts[0];
        $minute = str_pad($parts[1], 2, '0', STR_PAD_LEFT);

        if ($this === self::H24) {
            return sprintf('%02d:%s', $hour, $minute);
        }

        $suffix = $hour >= 12 ? 'p. m.' : 'a. m.';
        $hour12 = $hour % 12;
        if ($hour12 === 0) {
            $hour12 = 12;
        }

        return sprintf('%d:%s %s', $hour12, $minute, $suffix);
    }
}
