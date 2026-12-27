<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

/**
 * El orden de un listado: el fijado en el layout (hasta tres columnas) y la
 * columna que cada persona elige, recordada en su navegador.
 */
final class ListSort
{
    public static function cookieName(string $userId, string $type): string
    {
        return 'xplaya_s_' . substr(sha1($userId . '|' . $type), 0, 16);
    }

    /** @return array{0: ?string, 1: string} columna y sentido guardados como "campo:asc" */
    public static function remembered(string $value): array
    {
        [$field, $dir] = explode(':', $value, 2) + [1 => ''];

        return [$field === '' ? null : $field, $dir === 'desc' ? 'desc' : 'asc'];
    }

    /**
     * El orden fijado, sin las columnas que esta persona no puede leer.
     *
     * @param array<string, string> $sort
     * @param array<int, string> $readable
     * @return array<string, string>
     */
    public static function pinned(array $sort, array $readable): array
    {
        return array_intersect_key($sort, array_flip($readable));
    }
}
