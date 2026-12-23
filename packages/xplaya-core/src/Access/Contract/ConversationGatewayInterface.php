<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Channel\Conversation;
use Xplaya\Core\Access\Channel\Reply;

/** Conversations of the channels and their messages. */
interface ConversationGatewayInterface
{
    public function open(string $platform, string $senderId): Conversation;

    /** Does nothing if that message is already stored. */
    public function addInbound(string $conversationId, string $key, string $text, int $time): void;

    public function reply(string $key): ?Reply;

    public function addReply(string $conversationId, string $key, string $text): Reply;

    public function markSent(Reply $reply, string $conversationId): void;

    /**
     * The latest messages up to that incoming one, oldest first; unsent answers are left out.
     *
     * @return list<array{role: string, content: string}>
     */
    public function history(string $conversationId, string $inboundKey, int $limit): array;

    /** How many answers were written today, over all conversations. */
    public function repliesToday(): int;

    public function setStatus(string $conversationId, string $status): void;

    public function setRecord(string $conversationId, string $recordId): void;

    public function find(string $conversationId): ?Conversation;

    /**
     * Forgets everything about that person: message text and identifier. If
     * they write again, a new conversation starts.
     */
    public function erase(string $platform, string $senderId): void;

    /** @return int messages and conversations older than that, emptied */
    public function purge(int $olderThanDays): int;

    /** @return list<Conversation> the most recently written first; no message text */
    public function recent(int $limit): array;

    /** @return array<string, string> people who can receive notices, id => name */
    public function people(): array;
}
