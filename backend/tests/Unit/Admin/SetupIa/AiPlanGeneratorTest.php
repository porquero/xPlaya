<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin\SetupIa;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\AiCompletionInterface;
use Xplaya\Core\Access\Contract\FormulaEvaluatorInterface;
use Xplaya\Core\Access\Exception\AiUnavailableException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Admin\SetupIa\AiPlanGenerator;
use Xplaya\Core\Admin\SetupIa\OperationCatalog;
use Xplaya\Core\Admin\SetupIa\SchemaSnapshot;
use Xplaya\Core\Admin\SetupIa\SchemaSnapshotSource;
use Xplaya\Core\Admin\SetupIa\SetupPlanParser;
use Xplaya\Core\Admin\SetupIa\SetupPlanPrompt;
use Xplaya\Core\Admin\SetupIa\SetupPlanValidator;

/**
 * El generador con una IA falsa: respuestas fijas, sin red ni base. Cubre
 * el flujo completo (primer intento, reintento con los errores, entrega del
 * último intento) y el texto que se le envía a la IA.
 */
final class AiPlanGeneratorTest extends TestCase
{
    private const VALID_PLAN = [
        'version' => 1,
        'resumen' => 'Sucursales',
        'operaciones' => [
            ['id' => 'op1', 'op' => 'createEntity', 'motivo' => 'Los locales', 'args' => ['name' => 'Sucursal', 'table' => 'sucursal']],
            ['id' => 'op2', 'op' => 'addField', 'motivo' => 'La ciudad', 'args' => ['entity' => 'Sucursal', 'name' => 'ciudad', 'column' => 'ciudad', 'type' => 'string']],
        ],
        'supuestos' => [],
        'noSoportado' => [],
    ];

    private function validJson(): string
    {
        return json_encode(self::VALID_PLAN, JSON_THROW_ON_ERROR);
    }

    /** Un plan que referencia una entidad que no existe en ningún punto (V6). */
    private function brokenJson(): string
    {
        $plan = self::VALID_PLAN;
        $plan['operaciones'][1]['args']['entity'] = 'Fantasma';

        return json_encode($plan, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<int, string|\Throwable> $replies Una respuesta (o excepción) por llamada, en orden.
     */
    private function generator(array $replies, ?FakeCompletion &$completion = null): AiPlanGenerator
    {
        $completion = new FakeCompletion($replies);

        $formulas = new class implements FormulaEvaluatorInterface {
            public function evaluate(string $script, EntityMeta $meta, array $record): array
            {
                return [];
            }

            public function validate(string $script, EntityMeta $meta): void
            {
            }
        };

        $source = new class implements SchemaSnapshotSource {
            public function build(): SchemaSnapshot
            {
                return SchemaSnapshot::fromEntities([
                    [
                        'name' => 'Account', 'label' => 'Account', 'table' => 'account', 'codeDefined' => false,
                        'customizable' => true, 'ownScope' => true, 'teamScope' => true, 'formula' => null,
                        'fields' => [['name' => 'name', 'column' => 'name', 'label' => 'Nombre', 'type' => 'string', 'format' => null,
                            'nullable' => true, 'required' => false, 'readOnly' => false, 'enumValues' => [], 'enumSource' => null]],
                        'relations' => [],
                    ],
                ], true, ['label']);
            }
        };

        return new AiPlanGenerator($completion, $source, new SetupPlanParser(), new SetupPlanValidator($formulas, RealExpressions::make()), SetupPlanPrompt::fromResources());
    }

    public function test_a_valid_first_reply_is_returned_without_retrying(): void
    {
        $generator = $this->generator([$this->validJson()], $completion);

        $result = $generator->generate('quiero sucursales');

        self::assertTrue($result->isValid());
        self::assertSame(1, $result->attempts);
        self::assertCount(1, $completion->calls);
        self::assertStringContainsString('"createEntity"', $result->planText);
        self::assertStringContainsString("\n", $result->planText, 'el texto sale con sangría para el editor');
    }

    public function test_code_fences_and_surrounding_text_are_stripped(): void
    {
        $reply = "Aquí tienes el plan:\n```json\n" . $this->validJson() . "\n```\nQuedo atento.";

        $result = $this->generator([$reply])->generate('quiero sucursales');

        self::assertTrue($result->isValid());
    }

    public function test_an_invalid_first_reply_triggers_one_retry_with_the_errors(): void
    {
        $generator = $this->generator([$this->brokenJson(), $this->validJson()], $completion);

        $result = $generator->generate('quiero sucursales');

        self::assertTrue($result->isValid());
        self::assertSame(2, $result->attempts);
        self::assertCount(2, $completion->calls);

        $retryMessages = $completion->calls[1]['messages'];
        self::assertCount(3, $retryMessages);
        self::assertSame('assistant', $retryMessages[1]['role']);
        self::assertSame('user', $retryMessages[2]['role']);
        self::assertStringContainsString('op2', $retryMessages[2]['content']);
        self::assertStringContainsString('Fantasma', $retryMessages[2]['content']);
    }

    public function test_still_invalid_after_the_retry_returns_the_last_attempt_with_its_issues(): void
    {
        $generator = $this->generator([$this->brokenJson(), $this->brokenJson()], $completion);

        $result = $generator->generate('quiero sucursales');

        self::assertFalse($result->isValid());
        self::assertSame(2, $result->attempts);
        self::assertNotNull($result->plan);
        self::assertNotSame([], $result->issues);
        self::assertCount(2, $completion->calls, 'nunca más de un reintento');
    }

    public function test_a_reply_that_is_not_json_is_retried_and_reported(): void
    {
        $generator = $this->generator(['no puedo ayudarte con eso', 'tampoco'], $completion);

        $result = $generator->generate('quiero sucursales');

        self::assertFalse($result->isValid());
        self::assertNull($result->plan);
        self::assertSame('V1', $result->issues[0]->code);
        self::assertSame('tampoco', $result->planText);
    }

    public function test_if_the_retry_call_fails_the_first_attempt_is_delivered(): void
    {
        $generator = $this->generator([$this->brokenJson(), new AiUnavailableException('sin conexión')]);

        $result = $generator->generate('quiero sucursales');

        self::assertFalse($result->isValid());
        self::assertSame(1, $result->attempts);
        self::assertNotNull($result->plan);
    }

    public function test_if_the_first_call_fails_the_error_propagates(): void
    {
        $generator = $this->generator([new AiUnavailableException('La IA no está configurada')]);

        $this->expectException(AiUnavailableException::class);
        $generator->generate('quiero sucursales');
    }

    public function test_an_empty_instruction_is_rejected_before_calling_the_ai(): void
    {
        $generator = $this->generator([$this->validJson()], $completion);

        try {
            $generator->generate("   \n");
            self::fail('debía rechazar la instrucción vacía');
        } catch (\InvalidArgumentException) {
            self::assertCount(0, $completion->calls);
        }
    }

    public function test_an_overlong_instruction_is_rejected(): void
    {
        $generator = $this->generator([$this->validJson()], $completion);

        try {
            $generator->generate(str_repeat('a', AiPlanGenerator::MAX_INSTRUCTION_LENGTH + 1));
            self::fail('debía rechazar la instrucción larga');
        } catch (\InvalidArgumentException) {
            self::assertCount(0, $completion->calls);
        }
    }

    public function test_the_first_message_carries_the_schema_and_the_instruction(): void
    {
        $generator = $this->generator([$this->validJson()], $completion);

        $generator->generate('inventario para mi carnicería');

        $message = $completion->calls[0]['messages'][0]['content'];
        self::assertStringContainsString('inventario para mi carnicería', $message);
        self::assertStringContainsString('"Account"', $message);
        self::assertStringContainsString('"reservedTables"', $message);
    }

    public function test_the_system_prompt_lists_every_operation_and_the_limits(): void
    {
        $system = SetupPlanPrompt::fromResources()->system();

        foreach (OperationCatalog::names() as $op) {
            self::assertStringContainsString('`' . $op . '`', $system, $op);
        }
        self::assertStringContainsString('CONTEXTO DEL SISTEMA', $system);
        self::assertStringContainsString((string) SetupPlanValidator::MAX_OPERATIONS, $system);
        self::assertDoesNotMatchRegularExpression('/\{\{[A-Z_]+\}\}/', $system, 'ningún marcador queda sin reemplazar');
    }
}

/** IA de mentira: devuelve (o lanza) lo que se le programó, y recuerda con qué la llamaron. */
final class FakeCompletion implements AiCompletionInterface
{
    /** @var array<int, array{system: string, messages: array<int, array{role: string, content: string}>}> */
    public array $calls = [];

    /** @param array<int, string|\Throwable> $replies */
    public function __construct(private array $replies)
    {
    }

    public function complete(string $system, array $messages): string
    {
        $this->calls[] = ['system' => $system, 'messages' => $messages];
        $next = array_shift($this->replies);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return (string) $next;
    }
}
