<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * Procesador de variables de entorno "xplaya_dsn": acepta una URL de base de
 * datos cuya contraseña (o usuario) trae caracteres que una URL no admite sin
 * escapar (# ? / @ [ ] { } ~ % …) y devuelve la misma URL con el usuario y la
 * contraseña ya escapados, que es lo que el analizador de Doctrine espera.
 *
 * Una contraseña que ya viene escapada (%23, %7D…) se respeta tal cual. El
 * único caso ambiguo es una contraseña que contenga literalmente "%" seguido
 * de dos dígitos hexadecimales: se leería como un escape ya hecho.
 */
final class DatabaseUrlEnvProcessor implements EnvVarProcessorInterface
{
    public static function getProvidedTypes(): array
    {
        return ['xplaya_dsn' => 'string'];
    }

    public function getEnv(string $prefix, string $name, \Closure $getEnv): string
    {
        return self::normalize((string) $getEnv($name));
    }

    public static function normalize(string $url): string
    {
        $schemeEnd = strpos($url, '://');
        if ($schemeEnd === false) {
            return $url;
        }

        $scheme = substr($url, 0, $schemeEnd + 3);
        $rest = substr($url, $schemeEnd + 3);

        // El host, el puerto y la base no llevan "@": el último arroba separa las credenciales.
        $at = strrpos($rest, '@');
        if ($at === false) {
            return $url;
        }

        $credentials = substr($rest, 0, $at);
        $location = substr($rest, $at + 1);

        $colon = strpos($credentials, ':');
        $user = $colon === false ? $credentials : substr($credentials, 0, $colon);
        $password = $colon === false ? null : substr($credentials, $colon + 1);

        $encoded = self::escape($user);
        if ($password !== null) {
            $encoded .= ':' . self::escape($password);
        }

        return $scheme . $encoded . '@' . $location;
    }

    /** Escapa todo menos letras, dígitos, "-._~" y los %XX que ya estaban escapados. */
    private static function escape(string $value): string
    {
        $parts = preg_split('/(%[0-9A-Fa-f]{2})/', $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

        return implode('', array_map(
            static fn (string $part): string => preg_match('/^%[0-9A-Fa-f]{2}$/', $part) === 1 ? $part : rawurlencode($part),
            $parts,
        ));
    }
}
