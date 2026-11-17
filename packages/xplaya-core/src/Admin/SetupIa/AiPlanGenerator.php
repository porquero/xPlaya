<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

use Xplaya\Core\Access\Contract\AiCompletionInterface;
use Xplaya\Core\Access\Exception\AiUnavailableException;

/**
 * Pide el plan a la IA y lo revisa con las mismas reglas de siempre (parser
 * y validador). Si lo recibido no se puede leer o no pasa la validación,
 * hace UN reintento devolviéndole a la IA los errores; si sigue mal, entrega
 * el último intento con sus problemas para que la persona lo corrija a mano.
 * La IA solo propone: nada de lo que responde se ejecuta sin pasar por la
 * pantalla y por la aceptación del usuario.
 */
final class AiPlanGenerator implements PlanGeneratorInterface
{
    public const MAX_INSTRUCTION_LENGTH = 4000;

    public function __construct(
        private readonly AiCompletionInterface $completion,
        private readonly SchemaSnapshotSource $snapshots,
        private readonly SetupPlanParser $parser,
        private readonly SetupPlanValidator $validator,
        private readonly SetupPlanPrompt $prompt,
    ) {
    }

    public function generate(string $instruction): PlanGenerationResult
    {
        $instruction = trim($instruction);
        if ($instruction === '') {
            throw new \InvalidArgumentException('Escribe qué necesitas que configure el sistema.');
        }
        if (mb_strlen($instruction) > self::MAX_INSTRUCTION_LENGTH) {
            throw new \InvalidArgumentException(sprintf('La instrucción es demasiado larga (máximo %d caracteres).', self::MAX_INSTRUCTION_LENGTH));
        }

        $snapshot = $this->snapshots->build();
        $system = $this->prompt->system();
        $messages = [['role' => 'user', 'content' => $this->prompt->firstMessage($snapshot, $instruction)]];

        $reply = $this->completion->complete($system, $messages);
        $first = $this->evaluate($reply, $snapshot, 1);
        if ($first->isValid()) {
            return $first;
        }

        $messages[] = ['role' => 'assistant', 'content' => $reply];
        $messages[] = ['role' => 'user', 'content' => $this->prompt->retryMessage($first->issues)];

        try {
            $retry = $this->completion->complete($system, $messages);
        } catch (AiUnavailableException) {
            // El primer intento ya trae algo que la persona puede corregir a mano.
            return $first;
        }

        return $this->evaluate($retry, $snapshot, 2);
    }

    private function evaluate(string $reply, SchemaSnapshot $snapshot, int $attempt): PlanGenerationResult
    {
        $json = self::extractJson($reply);
        $parsed = $this->parser->parse($json);

        if ($parsed->plan === null) {
            return new PlanGenerationResult($json, null, $parsed->issues, $attempt);
        }

        $text = json_encode($parsed->plan->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        return new PlanGenerationResult(
            $text === false ? $json : $text,
            $parsed->plan,
            $this->validator->validate($parsed->plan, $snapshot),
            $attempt,
        );
    }

    /** Quita cercas de código y texto alrededor: se queda con lo que va del primer "{" al último "}". */
    public static function extractJson(string $reply): string
    {
        $reply = trim($reply);
        $start = strpos($reply, '{');
        $end = strrpos($reply, '}');
        if ($start === false || $end === false || $end < $start) {
            return $reply;
        }

        return substr($reply, $start, $end - $start + 1);
    }
}
