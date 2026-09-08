<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Contract\LabelResolverInterface;

/**
 * Punto unico de resolucion de etiquetas para la capa Http (docs/27):
 * controladores/EntityFormFields y Twig\LabelExtension pasan por aca en
 * vez de hablarle directo a LabelResolverInterface, para no repetir en
 * cada llamador "que locale, que default" (LocaleContext + humanize()).
 *
 * Convencion de label_key (ver tambien LabelDefinition, y el ejemplo que
 * reemplaza, Resources/i18n/{locale}/Account.json):
 *   'Account'            -> nombre singular de la entidad
 *   'Account.plural'     -> nombre plural de la entidad
 *   'Account.creditLimit' -> un campo o relacion puntual de esa entidad
 */
final class Labels
{
    public function __construct(
        private readonly LabelResolverInterface $resolver,
        private readonly LocaleContext $localeContext,
    ) {
    }

    public function entity(string $entityType): string
    {
        return $this->resolve($entityType, $entityType);
    }

    public function entityPlural(string $entityType, ?string $default = null): string
    {
        return $this->resolve($entityType . '.plural', $default ?? ($entityType . 's'));
    }

    /** Campo O relacion de $entityType - ambos comparten el mismo namespace de claves, ver docs/27. */
    public function field(string $entityType, string $logicalName): string
    {
        return $this->resolve($entityType . '.' . $logicalName, self::humanize($logicalName));
    }

    /**
     * Uso general desde Twig\LabelExtension. Si no se da $default, se
     * deriva humanizando lo que sigue al ultimo punto de $key - correcto
     * para una clave de campo ('Account.creditLimit' -> 'Credit limit'),
     * NO para '.plural' ni para una clave sin convencion de humanizacion -
     * esos casos deben pasar su propio $default explicito.
     */
    public function resolve(string $key, ?string $default = null): string
    {
        if ($default === null) {
            $lastSegment = str_contains($key, '.') ? substr($key, strrpos($key, '.') + 1) : $key;
            $default = self::humanize($lastSegment);
        }

        return $this->resolver->resolve(
            $key,
            $this->localeContext->current(),
            $this->localeContext->defaultLocale(),
            $default,
        );
    }

    /** 'creditLimit' -> 'Credit limit'. Mismo algoritmo que el placeholder que reemplaza (Http\EntityFormFields::humanize(), docs/04 §7). */
    public static function humanize(string $logicalName): string
    {
        $withSpaces = (string) preg_replace('/(?<!^)[A-Z]/', ' $0', $logicalName);

        return ucfirst(strtolower($withSpaces));
    }
}
