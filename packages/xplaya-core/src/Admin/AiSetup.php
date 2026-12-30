<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

/**
 * The first steps of a new instance: connecting the AI and the instruction
 * prepared for Setup IA when the person signed up. Both live as small files in
 * var/setup-ia, written by whoever installs the instance.
 */
final class AiSetup
{
    private const WELCOME = '/onboarding-pending';
    private const INSTRUCTION = '/instruction.txt';

    public function __construct(
        private readonly SystemSettingsAdministrator $settings,
        private readonly string $directory,
        private readonly ?string $anthropicKey = null,
        private readonly ?string $openRouterKey = null,
    ) {
    }

    /** Nobody saved a key on screen and the server brings none. */
    public function isPending(): bool
    {
        return trim((string) $this->anthropicKey) === ''
            && trim((string) $this->openRouterKey) === ''
            && !$this->settings->hasAiApiKey();
    }

    /** True until the first steps are shown once after installing. */
    public function awaitsWelcome(): bool
    {
        return is_file($this->directory . self::WELCOME) && $this->isPending();
    }

    public function welcomeShown(): void
    {
        if (is_file($this->directory . self::WELCOME)) {
            @unlink($this->directory . self::WELCOME);
        }
    }

    public function preparedInstruction(): string
    {
        $file = $this->directory . self::INSTRUCTION;

        return is_file($file) ? mb_substr(trim((string) file_get_contents($file)), 0, 4000) : '';
    }
}
