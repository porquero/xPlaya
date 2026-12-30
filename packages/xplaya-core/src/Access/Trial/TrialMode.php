<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Trial;

use Xplaya\Core\Access\Contract\DailyQuotaInterface;

/**
 * A free trial instance (XPLAYA_TRIAL=1). Its administrator has every
 * permission, so what a trial may not do is refused here, not with a role:
 * no new users, no calls to the internal network, no file storage elsewhere
 * and a daily ceiling on e-mail and AI requests.
 */
final class TrialMode
{
    public const EMAILS_PER_DAY = 50;
    public const AI_REQUESTS_PER_DAY = 20;

    public function __construct(
        private readonly bool $enabled = false,
        private readonly ?DailyQuotaInterface $quota = null,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function allowsEmail(): bool
    {
        return $this->take('email', self::EMAILS_PER_DAY);
    }

    public function allowsAiRequest(): bool
    {
        return $this->take('ai', self::AI_REQUESTS_PER_DAY);
    }

    private function take(string $name, int $limit): bool
    {
        return !$this->enabled || ($this->quota?->take($name, $limit) ?? false);
    }
}
