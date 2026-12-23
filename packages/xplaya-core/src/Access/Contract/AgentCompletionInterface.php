<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Channel\ChannelEventFailedException;

/** Asks the configured AI provider for a JSON answer, with a model and effort of the caller's choice. */
interface AgentCompletionInterface
{
    /**
     * @param list<array{role: string, content: string}> $messages starts and ends with "user"
     * @param array<string, mixed> $schema JSON schema of the answer
     * @return string the raw text; the caller validates it
     * @throws ChannelEventFailedException permanent unless it is worth trying again
     */
    public function complete(string $system, array $messages, array $schema, string $model, string $effort): string;
}
