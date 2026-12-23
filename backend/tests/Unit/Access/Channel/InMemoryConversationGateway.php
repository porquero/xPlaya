<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Channel;

use Xplaya\Core\Access\Channel\Conversation;
use Xplaya\Core\Access\Channel\Reply;
use Xplaya\Core\Access\Contract\ConversationGatewayInterface;

final class InMemoryConversationGateway implements ConversationGatewayInterface
{
    public string $status = Conversation::BY_AGENT;
    public ?string $recordId = null;
    public bool $disclosed = false;

    /** @var array<string, array{role: string, content: string, sent: bool}> */
    public array $messages = [];

    public function open(string $platform, string $senderId): Conversation
    {
        return new Conversation('c1', $platform, $senderId, $this->status, $this->recordId, $this->disclosed);
    }

    public function addInbound(string $conversationId, string $key, string $text, int $time): void
    {
        $this->messages[$key] ??= ['role' => 'user', 'content' => $text, 'sent' => true];
    }

    public function reply(string $key): ?Reply
    {
        return isset($this->messages[$key]) ? new Reply($key, $this->messages[$key]['content'], $this->messages[$key]['sent']) : null;
    }

    public function addReply(string $conversationId, string $key, string $text): Reply
    {
        $this->messages[$key] = ['role' => 'assistant', 'content' => $text, 'sent' => false];

        return new Reply($key, $text, false);
    }

    public function markSent(Reply $reply, string $conversationId): void
    {
        $this->messages[$reply->id]['sent'] = true;
        $this->disclosed = true;
    }

    public function history(string $conversationId, string $inboundKey, int $limit): array
    {
        $sent = array_filter($this->messages, static fn (array $m): bool => $m['sent']);

        return array_values(array_map(static fn (array $m): array => ['role' => $m['role'], 'content' => $m['content']], $sent));
    }

    public function repliesToday(): int
    {
        return count(array_filter($this->messages, static fn (array $m): bool => $m['role'] === 'assistant'));
    }

    public function setStatus(string $conversationId, string $status): void
    {
        $this->status = $status;
    }

    public function setRecord(string $conversationId, string $recordId): void
    {
        $this->recordId = $recordId;
    }

    public function recent(int $limit): array
    {
        return [];
    }

    public function people(): array
    {
        return ['u1' => 'Camila Soto'];
    }

    /** @var list<string> */
    public array $erased = [];

    public function find(string $conversationId): ?Conversation
    {
        return new Conversation($conversationId, 'page', '77', $this->status, $this->recordId);
    }

    public function erase(string $platform, string $senderId): void
    {
        $this->erased[] = $platform . ':' . $senderId;
    }

    public function purge(int $olderThanDays): int
    {
        return 0;
    }
}
