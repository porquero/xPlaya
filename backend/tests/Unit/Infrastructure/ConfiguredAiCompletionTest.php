<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\AiCompletionInterface;
use Xplaya\Core\Access\Contract\AiProviderInfoInterface;
use Xplaya\Core\Access\Exception\AiUnavailableException;
use Xplaya\Core\Infrastructure\Ai\ConfiguredAiCompletion;

/** AI_PROVIDER decide qué proveedor atiende; sin valor, Claude (Anthropic). */
final class ConfiguredAiCompletionTest extends TestCase
{
    private function fake(string $answer): AiCompletionInterface
    {
        return new class ($answer) implements AiCompletionInterface {
            public function __construct(private readonly string $answer)
            {
            }

            public function complete(string $system, array $messages): string
            {
                return $this->answer;
            }
        };
    }

    private function select(?string $provider): string
    {
        return (new ConfiguredAiCompletion($this->fake('desde-claude'), $this->fake('desde-openrouter'), $provider))
            ->complete('sys', [['role' => 'user', 'content' => 'hola']]);
    }

    public function test_without_a_value_it_uses_claude(): void
    {
        self::assertSame('desde-claude', $this->select(null));
        self::assertSame('desde-claude', $this->select(''));
        self::assertSame('desde-claude', $this->select('   '));
    }

    public function test_claude_and_its_alias_use_anthropic(): void
    {
        self::assertSame('desde-claude', $this->select('claude'));
        self::assertSame('desde-claude', $this->select('anthropic'));
    }

    public function test_openrouter_uses_openrouter_ignoring_case_and_spaces(): void
    {
        self::assertSame('desde-openrouter', $this->select('openrouter'));
        self::assertSame('desde-openrouter', $this->select('  OpenRouter '));
    }

    public function test_an_unknown_provider_fails_with_a_clear_message(): void
    {
        try {
            $this->select('gemini');
            self::fail('debía fallar con un proveedor desconocido');
        } catch (AiUnavailableException $e) {
            self::assertStringContainsString('AI_PROVIDER', $e->getMessage());
            self::assertStringContainsString('gemini', $e->getMessage());
            self::assertStringContainsString('openrouter', $e->getMessage());
        }
    }

    private function described(string $answer, string $description): AiCompletionInterface
    {
        return new class ($answer, $description) implements AiCompletionInterface, AiProviderInfoInterface {
            public function __construct(private readonly string $answer, private readonly string $description)
            {
            }

            public function complete(string $system, array $messages): string
            {
                return $this->answer;
            }

            public function describe(): string
            {
                return $this->description;
            }
        };
    }

    public function test_it_describes_the_active_provider(): void
    {
        $claude = $this->described('c', 'Claude · modelo-c');
        $openRouter = $this->described('o', 'OpenRouter · modelo-o');

        self::assertSame('Claude · modelo-c', (new ConfiguredAiCompletion($claude, $openRouter, null))->describe());
        self::assertSame('OpenRouter · modelo-o', (new ConfiguredAiCompletion($claude, $openRouter, 'openrouter'))->describe());
    }

    public function test_the_description_of_an_invalid_provider_explains_the_problem(): void
    {
        $text = (new ConfiguredAiCompletion($this->fake('c'), $this->fake('o'), 'gemini'))->describe();

        self::assertStringContainsString('AI_PROVIDER', $text);
        self::assertStringContainsString('gemini', $text);
    }

    public function test_a_provider_without_a_description_falls_back_to_a_generic_label(): void
    {
        self::assertSame('IA', (new ConfiguredAiCompletion($this->fake('c'), $this->fake('o'), 'claude'))->describe());
    }
}
