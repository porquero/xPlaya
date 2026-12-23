<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Channel;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Channel\MetaEventParser;
use Xplaya\Core\Access\Channel\MetaSignature;

final class MetaEventParserTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function messaging(string $object, array $item): array
    {
        return ['object' => $object, 'entry' => [['id' => 'PAGE', 'messaging' => [$item]]]];
    }

    public function testLeadIsReadOnce(): void
    {
        $events = (new MetaEventParser())->parse(['object' => 'page', 'entry' => [['id' => 'PAGE', 'changes' => [
            ['field' => 'leadgen', 'value' => ['leadgen_id' => '123', 'form_id' => '9', 'created_time' => 100]],
            ['field' => 'feed', 'value' => ['leadgen_id' => '456']],
        ]]]]);

        self::assertCount(1, $events);
        self::assertSame('leadgen:123', $events[0]->externalKey);
        self::assertSame(['leadgen_id' => '123', 'form_id' => '9'], $events[0]->payload);
    }

    public function testInstagramMessageIsDistinguished(): void
    {
        $body = self::messaging('instagram', ['sender' => ['id' => '77'], 'timestamp' => 5000, 'message' => ['mid' => 'm1', 'text' => ' hola ']]);

        [$event] = (new MetaEventParser())->parse($body);

        self::assertSame('instagram', $event->platform);
        self::assertSame('ig:77', $event->personKey);
        self::assertSame(5, $event->eventTime);
        self::assertSame('hola', $event->payload['text']);
    }

    public function testEchoesOwnMessagesReadsAndAttachmentsAreIgnored(): void
    {
        $parser = new MetaEventParser();
        foreach ([
            ['sender' => ['id' => '1'], 'message' => ['mid' => 'a', 'text' => 'x', 'is_echo' => true]],
            ['sender' => ['id' => 'PAGE'], 'message' => ['mid' => 'b', 'text' => 'x']],
            ['sender' => ['id' => '1'], 'read' => ['watermark' => 1]],
            ['sender' => ['id' => '1'], 'message' => ['mid' => 'c', 'attachments' => [['type' => 'image']]]],
        ] as $item) {
            self::assertSame([], $parser->parse(self::messaging('page', $item)));
        }
        self::assertSame([], $parser->parse(['object' => 'whatsapp', 'entry' => []]));
    }

    public function testLongMessageIdsAreHashed(): void
    {
        $body = self::messaging('page', ['sender' => ['id' => '1'], 'message' => ['mid' => str_repeat('m', 200), 'text' => 'x']]);

        [$event] = (new MetaEventParser())->parse($body);

        self::assertSame(68, strlen($event->externalKey));
    }

    public function testSignature(): void
    {
        $header = 'sha256=' . hash_hmac('sha256', '{"a":1}', 'secreto');

        self::assertTrue(MetaSignature::matches('{"a":1}', $header, 'secreto'));
        self::assertFalse(MetaSignature::matches('{"a":2}', $header, 'secreto'));
        self::assertFalse(MetaSignature::matches('{"a":1}', $header, 'otro'));
        self::assertFalse(MetaSignature::matches('{"a":1}', null, 'secreto'));
        self::assertFalse(MetaSignature::matches('{"a":1}', 'sha1=abc', 'secreto'));
    }
}
