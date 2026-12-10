<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * The AI provider, model and key an administrator saved in the settings
 * screen. All null when nothing was saved there, in which case the server
 * environment variables apply.
 */
interface AiConfigurationInterface
{
    public function provider(): ?string;

    public function model(): ?string;

    /** The key in plain text, only for making the request; never shown on screen. */
    public function apiKey(): ?string;
}
