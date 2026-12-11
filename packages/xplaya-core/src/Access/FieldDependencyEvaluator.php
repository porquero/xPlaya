<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Automation\ValueComparator;
use Xplaya\Core\Access\Meta\DependencyEffect;
use Xplaya\Core\Access\Meta\DependencyOperator;
use Xplaya\Core\Access\Meta\FieldDependency;

/**
 * Decide, para un registro, qué campos quedan ocultos y cuáles son
 * obligatorios según las dependencias de su entidad. PHP puro: sin base de
 * datos ni Symfony, así se prueba con valores sueltos.
 *
 * Reglas de combinación:
 * - Varias reglas del mismo campo y el mismo efecto se combinan con O.
 * - Un campo oculto cuenta como vacío para quien dependa de él, así que una
 *   cadena de dependencias se resuelve sola; un ciclo (que el guardado de
 *   reglas ya rechaza) se corta tratando como visible al campo en curso.
 * - Un campo oculto nunca es obligatorio.
 */
final class FieldDependencyEvaluator
{
    /**
     * @param array<int, FieldDependency> $rules
     * @param array<string, mixed> $record Nombre lógico => valor
     */
    public function evaluate(array $rules, array $record): DependencyState
    {
        if ($rules === []) {
            return new DependencyState();
        }

        // Quien no indica el estado del registro evalúa uno ya guardado.
        $record[FieldDependency::RECORD_STATE] ??= FieldDependency::STATE_SAVED;

        $visibleRules = [];
        $requiredRules = [];
        $readOnlyRules = [];
        foreach ($rules as $rule) {
            match ($rule->effect) {
                DependencyEffect::Visible, DependencyEffect::Hidden => $visibleRules[$rule->targetField][] = $rule,
                DependencyEffect::Required => $requiredRules[$rule->targetField][] = $rule,
                DependencyEffect::ReadOnly => $readOnlyRules[$rule->targetField][] = $rule,
            };
        }

        $memo = [];
        $inProgress = [];
        $hidden = [];
        $required = [];
        $readOnly = [];

        foreach (array_keys($visibleRules + $requiredRules + $readOnlyRules) as $field) {
            if (!$this->isVisible($field, $visibleRules, $record, $memo, $inProgress)) {
                $hidden[$field] = true;

                continue;
            }

            foreach ($requiredRules[$field] ?? [] as $rule) {
                if ($this->holds($rule, $this->effectiveValue($rule->controllerField, $visibleRules, $record, $memo, $inProgress))) {
                    $required[$field] = true;

                    break;
                }
            }

            foreach ($readOnlyRules[$field] ?? [] as $rule) {
                if ($this->holds($rule, $this->effectiveValue($rule->controllerField, $visibleRules, $record, $memo, $inProgress))) {
                    $readOnly[$field] = true;

                    break;
                }
            }
        }

        return new DependencyState($hidden, $required, $readOnly);
    }

    /**
     * @param array<string, array<int, FieldDependency>> $visibleRules
     * @param array<string, mixed> $record
     * @param array<string, bool> $memo
     * @param array<string, true> $inProgress
     */
    private function isVisible(string $field, array $visibleRules, array $record, array &$memo, array &$inProgress): bool
    {
        if (!isset($visibleRules[$field])) {
            return true;
        }

        if (isset($memo[$field])) {
            return $memo[$field];
        }

        if (isset($inProgress[$field])) {
            return true;
        }

        $inProgress[$field] = true;
        // "Mostrar": visible solo si alguna se cumple. "Ocultar": oculto si
        // alguna se cumple. Si hay de las dos, ocultar gana.
        $hasShow = false;
        $shown = false;
        $hiddenByRule = false;
        foreach ($visibleRules[$field] as $rule) {
            $holds = $this->holds($rule, $this->effectiveValue($rule->controllerField, $visibleRules, $record, $memo, $inProgress));
            if ($rule->effect === DependencyEffect::Hidden) {
                $hiddenByRule = $hiddenByRule || $holds;
            } else {
                $hasShow = true;
                $shown = $shown || $holds;
            }
        }
        $visible = !$hiddenByRule && (!$hasShow || $shown);
        unset($inProgress[$field]);

        return $memo[$field] = $visible;
    }

    /**
     * @param array<string, array<int, FieldDependency>> $visibleRules
     * @param array<string, mixed> $record
     * @param array<string, bool> $memo
     * @param array<string, true> $inProgress
     */
    private function effectiveValue(string $field, array $visibleRules, array $record, array &$memo, array &$inProgress): mixed
    {
        return $this->isVisible($field, $visibleRules, $record, $memo, $inProgress) ? ($record[$field] ?? null) : null;
    }

    private function holds(FieldDependency $rule, mixed $value): bool
    {
        return match ($rule->operator) {
            DependencyOperator::Empty => ValueComparator::isEmpty($value),
            DependencyOperator::NotEmpty => !ValueComparator::isEmpty($value),
            DependencyOperator::Equals, DependencyOperator::In => $this->matchesAny($value, $rule->values),
            DependencyOperator::NotIn => !$this->matchesAny($value, $rule->values),
        };
    }

    /** @param array<int, string> $candidates */
    private function matchesAny(mixed $value, array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            if (ValueComparator::equals($value, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
