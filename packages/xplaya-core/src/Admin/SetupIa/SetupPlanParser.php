<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * Lee el JSON de un plan y verifica solo su FORMA (reglas V1 a V4 del
 * contrato): JSON válido, claves presentes, operaciones del catálogo,
 * argumentos completos y del tipo correcto, ids sin repetir. Que los
 * valores tengan sentido contra el esquema real lo decide
 * SetupPlanValidator.
 */
final class SetupPlanParser
{
    private const MODULE_NAME_MAX = 60;
    private const MODULE_DEFAULT_ICON = 'folder';

    public function parse(string $json): PlanParseResult
    {
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $this->failed([new PlanIssue(null, 'V1', 'El plan no es un JSON válido: ' . $e->getMessage() . '.')]);
        }

        if (!is_array($data) || array_is_list($data)) {
            return $this->failed([new PlanIssue(null, 'V1', 'El plan debe ser un objeto JSON con las claves version, resumen, operaciones, supuestos y noSoportado.')]);
        }

        $issues = [];

        if (($data['version'] ?? null) !== SetupPlan::SUPPORTED_VERSION) {
            $issues[] = new PlanIssue(null, 'V1', sprintf('La clave "version" debe ser %d.', SetupPlan::SUPPORTED_VERSION));
        }

        $summary = $data['resumen'] ?? null;
        if (!is_string($summary) || trim($summary) === '') {
            $issues[] = new PlanIssue(null, 'V1', 'Falta la clave "resumen" (texto no vacío).');
            $summary = '';
        }

        $module = $this->readModule($data, $issues);
        $assumptions = $this->readAssumptions($data, $issues);
        $unsupported = $this->readUnsupported($data, $issues);

        $rawOperations = $data['operaciones'] ?? null;
        $operations = [];
        if (!is_array($rawOperations) || !array_is_list($rawOperations)) {
            $issues[] = new PlanIssue(null, 'V1', 'La clave "operaciones" debe ser una lista.');
        } else {
            $operations = $this->readOperations($rawOperations, $issues);
        }

        if ($issues !== []) {
            return $this->failed($issues);
        }

        return new PlanParseResult(new SetupPlan((string) $summary, $operations, $assumptions, $unsupported, $module), []);
    }

    /**
     * @param array<int, mixed> $rawOperations
     * @param array<int, PlanIssue> $issues
     * @return array<int, PlanOperation>
     */
    private function readOperations(array $rawOperations, array &$issues): array
    {
        $operations = [];
        $seenIds = [];

        foreach ($rawOperations as $index => $raw) {
            $position = $index + 1;

            if (!is_array($raw) || array_is_list($raw)) {
                $issues[] = new PlanIssue(null, 'V1', sprintf('La operación número %d no es un objeto.', $position));
                continue;
            }

            $id = $raw['id'] ?? null;
            if (!is_string($id) || trim($id) === '') {
                $issues[] = new PlanIssue(null, 'V1', sprintf('La operación número %d no tiene "id".', $position));
                continue;
            }

            if (isset($seenIds[$id])) {
                $issues[] = new PlanIssue($id, 'V4', sprintf('El id "%s" está repetido.', $id));
                continue;
            }
            $seenIds[$id] = true;

            $motivo = $raw['motivo'] ?? null;
            if (!is_string($motivo) || trim($motivo) === '') {
                $issues[] = new PlanIssue($id, 'V1', 'Falta el "motivo" (una frase que explique para qué sirve la operación).');
                continue;
            }

            $op = $raw['op'] ?? null;
            if (!is_string($op) || !OperationCatalog::has($op)) {
                $issues[] = new PlanIssue($id, 'V2', sprintf(
                    'La operación "%s" no existe. Las permitidas son: %s.',
                    is_scalar($op) ? (string) $op : '(vacía)',
                    implode(', ', OperationCatalog::names()),
                ));
                continue;
            }

            $args = $raw['args'] ?? null;
            if (!is_array($args) || ($args !== [] && array_is_list($args))) {
                $issues[] = new PlanIssue($id, 'V3', 'La clave "args" debe ser un objeto.');
                continue;
            }

            $before = count($issues);
            $this->checkArguments($id, $op, $args, $issues);
            if (count($issues) > $before) {
                continue;
            }

            $operations[] = new PlanOperation($id, $op, trim($motivo), $args);
        }

        return $operations;
    }

    /**
     * @param array<string, mixed> $args
     * @param array<int, PlanIssue> $issues
     */
    private function checkArguments(string $id, string $op, array $args, array &$issues): void
    {
        $required = OperationCatalog::required($op);
        $optional = OperationCatalog::optional($op);

        foreach ($required as $name => $type) {
            if (!array_key_exists($name, $args) || $args[$name] === null) {
                $issues[] = new PlanIssue($id, 'V3', sprintf('Falta el argumento obligatorio "%s".', $name));
                continue;
            }

            if (!$this->hasType($args[$name], $type)) {
                $issues[] = new PlanIssue($id, 'V3', sprintf('El argumento "%s" debe ser de tipo %s.', $name, $this->typeLabel($type)));
            }
        }

        foreach ($args as $name => $value) {
            if (isset($required[$name])) {
                continue;
            }

            if (!isset($optional[$name])) {
                $issues[] = new PlanIssue($id, 'V3', sprintf('El argumento "%s" no existe en la operación %s.', (string) $name, $op));
                continue;
            }

            if ($value !== null && !$this->hasType($value, $optional[$name])) {
                $issues[] = new PlanIssue($id, 'V3', sprintf('El argumento "%s" debe ser de tipo %s.', (string) $name, $this->typeLabel($optional[$name])));
            }
        }
    }

    private function hasType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'bool' => is_bool($value),
            'list' => is_array($value) && array_is_list($value),
            'map' => is_array($value) && ($value === [] || !array_is_list($value)),
            default => false,
        };
    }

    private function typeLabel(string $type): string
    {
        return match ($type) {
            'string' => 'texto',
            'bool' => 'verdadero/falso',
            'list' => 'lista',
            'map' => 'objeto',
            default => $type,
        };
    }

    /**
     * "modulo" es opcional: el nombre del grupo del menú donde quedarán las
     * entidades nuevas. Se puede cambiar libremente antes de ejecutar.
     *
     * @param array<string, mixed> $data
     * @param array<int, PlanIssue> $issues
     * @return array{name: string, icon: string}|null
     */
    private function readModule(array $data, array &$issues): ?array
    {
        $raw = $data['modulo'] ?? null;
        if ($raw === null) {
            return null;
        }

        if (!is_array($raw) || array_is_list($raw)) {
            $issues[] = new PlanIssue(null, 'V1', 'La clave "modulo" debe ser un objeto con "nombre" (y opcionalmente "icono"), o faltar.');

            return null;
        }

        foreach (array_keys($raw) as $key) {
            if ($key !== 'nombre' && $key !== 'icono') {
                $issues[] = new PlanIssue(null, 'V1', sprintf('"modulo" no admite la clave "%s": solo "nombre" e "icono".', (string) $key));

                return null;
            }
        }

        $name = $raw['nombre'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > self::MODULE_NAME_MAX) {
            $issues[] = new PlanIssue(null, 'V1', sprintf('"modulo.nombre" debe ser un texto de 1 a %d caracteres.', self::MODULE_NAME_MAX));

            return null;
        }

        $icon = $raw['icono'] ?? self::MODULE_DEFAULT_ICON;
        if (!is_string($icon) || preg_match('/^[a-z][a-z0-9-]{0,39}$/', $icon) !== 1) {
            $issues[] = new PlanIssue(null, 'V1', '"modulo.icono" debe ser un nombre de ícono en minúsculas (por ejemplo "folder" o "shield-check").');

            return null;
        }

        return ['name' => trim($name), 'icon' => $icon];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, PlanIssue> $issues
     * @return array<int, string>
     */
    private function readAssumptions(array $data, array &$issues): array
    {
        $raw = $data['supuestos'] ?? null;
        if (!is_array($raw) || !array_is_list($raw)) {
            $issues[] = new PlanIssue(null, 'V1', 'La clave "supuestos" debe ser una lista de textos (puede ir vacía).');

            return [];
        }

        $assumptions = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                $issues[] = new PlanIssue(null, 'V1', 'Cada elemento de "supuestos" debe ser un texto.');

                return [];
            }
            $assumptions[] = $item;
        }

        return $assumptions;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, PlanIssue> $issues
     * @return array<int, array{requerimiento: string, alternativa: string}>
     */
    private function readUnsupported(array $data, array &$issues): array
    {
        $raw = $data['noSoportado'] ?? null;
        if (!is_array($raw) || !array_is_list($raw)) {
            $issues[] = new PlanIssue(null, 'V1', 'La clave "noSoportado" debe ser una lista (puede ir vacía).');

            return [];
        }

        $unsupported = [];
        foreach ($raw as $item) {
            if (!is_array($item) || !is_string($item['requerimiento'] ?? null) || !is_string($item['alternativa'] ?? null)) {
                $issues[] = new PlanIssue(null, 'V1', 'Cada elemento de "noSoportado" necesita "requerimiento" y "alternativa" (textos).');

                return [];
            }
            $unsupported[] = ['requerimiento' => $item['requerimiento'], 'alternativa' => $item['alternativa']];
        }

        return $unsupported;
    }

    /** @param array<int, PlanIssue> $issues */
    private function failed(array $issues): PlanParseResult
    {
        return new PlanParseResult(null, $issues);
    }
}
