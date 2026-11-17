<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\AiCompletionInterface;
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
}
