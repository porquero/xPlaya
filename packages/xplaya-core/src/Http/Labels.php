<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\LabelResolverInterface;
use Xplaya\Core\Access\Meta\RelationType;

/**
 * Punto unico de resolucion de etiquetas para la capa Http:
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
    private const SYSTEM_FIELD_LABELS = [
        'assignedUserId' => ['Ui.campoUsuarioAsignado', 'Usuario asignado'],
        'createdAt' => ['Ui.campoCreadoEl', 'Creado el'],
        'modifiedAt' => ['Ui.campoModificadoEl', 'Modificado el'],
        'createdById' => ['Ui.campoCreadoPor', 'Creado por'],
        'modifiedById' => ['Ui.campoModificadoPor', 'Modificado por'],
    ];

    public function __construct(
        private readonly LabelResolverInterface $resolver,
        private readonly LocaleContext $localeContext,
        private readonly ?EntityMetaProviderInterface $entities = null,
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

    /** Campo O relacion de $entityType - ambos comparten el mismo namespace de claves. */
    public function field(string $entityType, string $logicalName): string
    {
        if ($logicalName === \Xplaya\Core\Access\Meta\FieldDependency::RECORD_STATE) {
            return $this->resolve('Ui.estadoDelRegistro', 'Estado del registro');
        }

        $key = $entityType . '.' . $logicalName;

        return $this->resolve($key, $this->foreignKeyDefault($key) ?? $this->systemFieldDefault($logicalName) ?? self::humanize($logicalName));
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
            $default = $this->foreignKeyDefault($key)
                ?? (str_contains($key, '.') ? $this->systemFieldDefault($lastSegment) : null)
                ?? self::humanize($lastSegment);
        }

        return $this->resolver->resolve(
            $key,
            $this->localeContext->current(),
            $this->localeContext->defaultLocale(),
            $default,
        );
    }

    /**
     * The columns every entity gets from the system have no label of their own
     * in an entity created by an administrator; without this they would show
     * their technical name.
     */
    private function systemFieldDefault(string $logicalName): ?string
    {
        $known = self::SYSTEM_FIELD_LABELS[$logicalName] ?? null;

        return $known === null ? null : $this->resolve($known[0], $known[1]);
    }

    /**
     * Etiqueta por defecto del campo que guarda la clave de una relación
     * ("Contact.accountId" cuando Contact tiene la relación "account"): el
     * nombre de la entidad a la que apunta ("Cuenta"), o la etiqueta que se
     * le haya puesto a la relación. Solo es el valor de respaldo: una etiqueta
     * cargada para el campo siempre gana. Sin relación que lo explique, null y
     * se humaniza el nombre como siempre.
     */
    private function foreignKeyDefault(string $key): ?string
    {
        if ($this->entities === null || !str_contains($key, '.')) {
            return null;
        }

        $dot = strrpos($key, '.');
        $entityType = substr($key, 0, $dot);
        $field = substr($key, $dot + 1);

        if (strlen($field) <= 2 || !str_ends_with($field, 'Id')) {
            return null;
        }

        $relationName = substr($field, 0, -2);

        try {
            $relation = $this->entities->get($entityType)->relation($relationName);
        } catch (\Throwable) {
            return null;
        }

        if ($relation === null || $relation->type !== RelationType::BelongsTo) {
            return null;
        }

        return $this->resolver->resolve(
            $entityType . '.' . $relationName,
            $this->localeContext->current(),
            $this->localeContext->defaultLocale(),
            $this->entity($relation->targetEntity),
        );
    }

    /** 'creditLimit' -> 'Credit limit'. Mismo algoritmo que el placeholder que reemplaza (Http\EntityFormFields::humanize()). */
    public static function humanize(string $logicalName): string
    {
        $withSpaces = (string) preg_replace('/(?<!^)[A-Z]/', ' $0', $logicalName);

        return ucfirst(strtolower($withSpaces));
    }
}
