<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Cómo se muestra un valor de fecha en listado/detalle (B045) - un valor
 * GLOBAL del sistema (Admin\SystemSettingsAdministrator::getDateFormat(),
 * `/admin/settings`), nunca por campo: aplica por igual a todo
 * `FieldType::Date`/`DateTime` de cualquier entidad, mismo criterio que
 * la moneda base (B036) - un solo valor para todo el sistema, no una
 * configuración repetida entidad por entidad.
 *
 * Deliberadamente un ENUM cerrado de tres formas, no un patrón de
 * `strftime`/ICU libre a elección del administrador: guardar y validar
 * un patrón de texto arbitrario abriría la puerta a un formato roto que
 * recién se descubre en producción, mostrando basura en cada fecha del
 * sistema - un enum cerrado nunca puede quedar mal formado. Mismo
 * espíritu que `Access\Meta\FieldEnumOption`/`LinkTemplate`: alcanza con
 * las formas reales que un administrador latinoamericano necesita, y
 * sumar una cuarta el día que haga falta es un caso más acá.
 *
 * `render()`/`renderMonthYear()` reciben el valor CRUDO que MySQL/MariaDB
 * siempre entrega para una columna DATE ('YYYY-MM-DD', sin hora) y nunca
 * revientan ante algo que no calce con ese formato - devuelven el valor
 * tal cual llegó en vez de tirar una excepción, porque esto corre en el
 * camino de LECTURA (listado/detalle), donde una fila con un dato viejo o
 * raro no puede tumbar la página entera.
 */
enum DateDisplayFormat: string
{
    case Dmy = 'dmy';
    case Mdy = 'mdy';
    case Ymd = 'ymd';

    /** Etiqueta para el <select> de "/admin/settings" - ver Http\Controller\SystemSettingsPageController. */
    public function label(): string
    {
        return match ($this) {
            self::Dmy => 'Día/Mes/Año (31/12/2026)',
            self::Mdy => 'Mes/Día/Año (12/31/2026)',
            self::Ymd => 'Año-Mes-Día (2026-12-31)',
        };
    }

    /** $isoDate: 'YYYY-MM-DD'. Cualquier otra forma (null, vacío, corrupto) se devuelve sin tocar. */
    public function render(?string $isoDate): ?string
    {
        if ($isoDate === null) {
            return null;
        }

        // preg_match, no un simple explode('-')+count(): un valor corrupto
        // que igual tenga dos guiones ("not-a-date") pasaba el chequeo de
        // count() === 3 y se reordenaba igual, mostrando basura en vez de
        // devolverse tal cual - detectado escribiendo el test de este
        // método, antes de que llegara a ningún consumidor real.
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $isoDate, $m) !== 1) {
            return $isoDate;
        }

        [, $year, $month, $day] = $m;

        return match ($this) {
            self::Dmy => "{$day}/{$month}/{$year}",
            self::Mdy => "{$month}/{$day}/{$year}",
            self::Ymd => "{$year}-{$month}-{$day}",
        };
    }

    /**
     * B045: variante para `DatePrecision::MonthYear` - mismo valor crudo
     * 'YYYY-MM-DD' (el día sigue siendo "01" en la fila, ver el docblock
     * de DatePrecision), pero el texto mostrado omite el día por
     * completo. Dmy y Mdy comparten la misma salida acá ("MM/AAAA") -
     * quitarle el día a "31/12/2026"/"12/31/2026" deja el mismo mes/año
     * en las dos formas, la diferencia entre esos dos formatos deja de
     * existir sin un día que ordenar contra el mes.
     */
    public function renderMonthYear(?string $isoDate): ?string
    {
        if ($isoDate === null) {
            return null;
        }

        // Mismo motivo que el preg_match de render() de arriba - acepta
        // 'YYYY-MM' o 'YYYY-MM-DD' (el dia, si viene, se ignora a
        // proposito: ver el docblock de la clase).
        if (preg_match('/^(\d{4})-(\d{2})(?:-\d{2})?$/', $isoDate, $m) !== 1) {
            return $isoDate;
        }

        [, $year, $month] = $m;

        return match ($this) {
            self::Dmy, self::Mdy => "{$month}/{$year}",
            self::Ymd => "{$year}-{$month}",
        };
    }
}
