<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * Arma lo que se le envía a la IA. Tres partes: el texto de sistema (qué es
 * xPlaya y qué formato de plan se espera, ambos en Resources/setup_ia), la
 * foto del esquema actual y la instrucción de la persona. La lista de
 * operaciones del texto de sistema sale de OperationCatalog, así que no
 * puede quedar desfasada de lo que el parser acepta.
 */
final class SetupPlanPrompt
{
    public function __construct(
        private readonly string $context,
        private readonly string $format,
    ) {
    }

    public static function fromResources(?string $directory = null): self
    {
        $directory ??= dirname(__DIR__, 2) . '/Resources/setup_ia';
        $read = static function (string $file) use ($directory): string {
            $text = file_get_contents($directory . '/' . $file);
            if ($text === false) {
                throw new \RuntimeException(sprintf('No se pudo leer el texto de Setup IA "%s".', $file));
            }

            return $text;
        };

        return new self($read('prompt-contexto.md'), $read('prompt-formato.md'));
    }

    public function system(): string
    {
        $operations = [];
        foreach (OperationCatalog::names() as $op) {
            $args = [];
            foreach (OperationCatalog::required($op) as $name => $type) {
                $args[] = $name . '*' . $this->typeHint($type);
            }
            foreach (OperationCatalog::optional($op) as $name => $type) {
                $args[] = $name . $this->typeHint($type);
            }
            $operations[] = '- `' . $op . '`: ' . implode(', ', $args);
        }

        $format = strtr($this->format, [
            '{{OPERACIONES}}' => implode("\n", $operations),
            '{{MAX_OPERACIONES}}' => (string) SetupPlanValidator::MAX_OPERATIONS,
            '{{MAX_ENTIDADES}}' => (string) SetupPlanValidator::MAX_NEW_ENTITIES,
        ]);

        return rtrim($this->context) . "\n\n" . rtrim($format) . "\n";
    }

    public function firstMessage(SchemaSnapshot $snapshot, string $instruction): string
    {
        return "ESQUEMA ACTUAL (JSON, solo estructura):\n" . $snapshot->toJson()
            . "\n\nREQUERIMIENTO DEL USUARIO:\n" . trim($instruction)
            . "\n\nDevuelve el plan como un único objeto JSON, sin texto adicional.";
    }

    /** @param array<int, PlanIssue> $issues */
    public function retryMessage(array $issues): string
    {
        $lines = [];
        foreach ($issues as $issue) {
            $lines[] = sprintf('- [%s · %s] %s', $issue->operationId ?? 'plan', $issue->code, $issue->message);
        }

        return "El sistema rechazó tu plan por estos problemas:\n" . implode("\n", $lines)
            . "\n\nCorrígelos y devuelve el plan COMPLETO de nuevo (todas las operaciones, no solo las corregidas), "
            . 'como un único objeto JSON, sin texto adicional.';
    }

    private function typeHint(string $type): string
    {
        return match ($type) {
            'bool' => ' (true/false)',
            'list' => ' (lista)',
            'map' => ' (objeto)',
            default => '',
        };
    }
}
