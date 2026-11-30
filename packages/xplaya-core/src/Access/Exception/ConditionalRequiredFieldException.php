<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

use Xplaya\Core\Access\Meta\DependencyOperator;

/**
 * Un campo que una dependencia vuelve obligatorio llegó vacío. Extiende
 * AccessException por el mismo motivo que RequiredFieldMissingException:
 * fluye por los mismos catch de los controladores y se mapea a 422 en la
 * API. El mensaje nombra el campo de referencia pero nunca su valor real:
 * si el rol no puede leerlo, no debe enterarse por esta vía.
 *
 * @api
 */
final class ConditionalRequiredFieldException extends AccessException
{
    /**
     * @param array<int, string> $values Valores de la condición que se cumplió (códigos, no etiquetas)
     */
    public function __construct(
        public readonly string $entityType,
        public readonly string $field,
        public readonly string $controllerField,
        public readonly DependencyOperator $operator = DependencyOperator::NotEmpty,
        public readonly array $values = [],
    ) {
        parent::__construct(sprintf('El campo %s es requerido cuando %s %s.', $field, $controllerField, self::conditionText($operator, $values)));
    }

    /** Mismo mensaje en HTML, con las etiquetas visibles en negrita (se escapan aquí). */
    public static function htmlMessageFor(string $fieldLabel, string $controllerLabel, DependencyOperator $operator, array $values): string
    {
        return sprintf(
            'El campo <strong>%s</strong> es requerido cuando <strong>%s</strong> %s.',
            htmlspecialchars($fieldLabel, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($controllerLabel, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars(self::conditionText($operator, $values), ENT_QUOTES, 'UTF-8'),
        );
    }

    /** @param array<int, string> $values */
    private static function conditionText(DependencyOperator $operator, array $values): string
    {
        $list = implode(', ', $values);

        return match ($operator) {
            DependencyOperator::Equals => 'es ' . $list,
            DependencyOperator::In => 'es alguno de: ' . $list,
            DependencyOperator::NotIn => 'no es ninguno de: ' . $list,
            DependencyOperator::Empty => 'está vacío',
            DependencyOperator::NotEmpty => 'tiene valor',
        };
    }
}
