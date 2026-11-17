<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * El plan que devuelve la IA (o que el usuario edita): una lista ordenada de
 * operaciones más las listas de supuestos y de lo que xPlaya no puede hacer.
 * Solo contiene datos ya verificados en su forma por SetupPlanParser.
 */
final class SetupPlan
{
    public const SUPPORTED_VERSION = 1;

    /**
     * @param array<int, PlanOperation> $operations
     * @param array<int, string> $assumptions
     * @param array<int, array{requerimiento: string, alternativa: string}> $unsupported
     * @param array{name: string, icon: string}|null $module Grupo del menú donde quedan las entidades que el plan
     *        agregue con "addEntityToModule"; null si el plan no agrupa nada.
     */
    public function __construct(
        public readonly string $summary,
        public readonly array $operations,
        public readonly array $assumptions = [],
        public readonly array $unsupported = [],
        public readonly ?array $module = null,
    ) {
    }

    /**
     * La misma forma que lee SetupPlanParser, para guardar el plan (p. ej. en
     * la sesión) y volver a leerlo sin pérdida.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $module = $this->module === null ? [] : ['modulo' => ['nombre' => $this->module['name'], 'icono' => $this->module['icon']]];

        return [
            'version' => self::SUPPORTED_VERSION,
            'resumen' => $this->summary,
            ...$module,
            'operaciones' => array_map(static fn (PlanOperation $op): array => $op->toArray(), $this->operations),
            'supuestos' => $this->assumptions,
            'noSoportado' => $this->unsupported,
        ];
    }
}
