<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Channel;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Channel\AgentReply;
use Xplaya\Core\Access\Channel\ChannelActor;
use Xplaya\Core\Access\Channel\ChannelEvent;
use Xplaya\Core\Access\Channel\ChannelEventFailedException;
use Xplaya\Core\Access\Channel\Conversation;
use Xplaya\Core\Access\Channel\GraphClient;
use Xplaya\Core\Access\Channel\LeadStore;
use Xplaya\Core\Access\Channel\MessageHandler;
use Xplaya\Core\Access\Connector\OutboundRequest;
use Xplaya\Core\Access\Connector\OutboundResponse;
use Xplaya\Core\Access\Contract\AgentCompletionInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\HttpCallerInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\NotificationGatewayInterface;
use Xplaya\Core\Access\Contract\ServiceCredentialGatewayInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Notification\Notifier;
use Xplaya\Core\Access\Query\ResultCollection;
use Xplaya\Core\Infrastructure\Crypto\OpenSslSecretCipher;

final class MessageHandlerTest extends TestCase
{
    private InMemoryChannelGateway $gateway;
    private InMemoryConversationGateway $conversations;

    /** @var list<string> texts sent to Meta */
    private array $sent = [];

    /** @var list<array<string, string>> records created */
    private array $created = [];

    private int $asked = 0;
    private int $notices = 0;
    private int $metaStatus = 200;

    protected function setUp(): void
    {
        $this->gateway = new InMemoryChannelGateway();
        $this->gateway->pageToken = (new OpenSslSecretCipher('x'))->encrypt('token');
        $this->gateway->agentConfig = ['instructions' => 'Atiende consultas.', 'notifyUserId' => 'u1'];
        $this->gateway->leadConfig = [
            'serviceUserId' => 'svc',
            'entityType' => 'Prospect',
            'externalIdField' => 'externalId',
            'fields' => ['name' => 'name', 'origin' => 'origin', 'status' => 'status'],
            'questions' => ['¿En qué comuna vives?' => 'district'],
            'values' => ['originFacebook' => 'facebook', 'statusNew' => 'new', 'statusDerived' => 'derived'],
        ];
        $this->conversations = new InMemoryConversationGateway();
    }

    public function testAnswersSavesAndTellsItIsAnAssistantOnlyOnce(): void
    {
        $handler = $this->handler($this->answer(['name' => 'Camila', 'extra_district' => 'Providencia', 'status' => 'inventado']));

        $handler->handle($this->event('m1'));
        $handler->handle($this->event('m2'));

        self::assertSame(['Te responde un asistente automático.' . "\n\n" . 'Hola', 'Hola'], $this->sent);
        self::assertSame(
            ['name' => 'Camila', 'district' => 'Providencia', 'origin' => 'facebook', 'status' => 'new', 'externalId' => 'fb_77'],
            $this->created[0],
        );
    }

    public function testAnInvalidAnswerSavesNoDataAndHandsOff(): void
    {
        $handler = $this->handler('claro, te ayudo');

        try {
            $handler->handle($this->event('m1'));
            self::fail('expected a failure');
        } catch (ChannelEventFailedException $e) {
            self::assertTrue($e->permanent);
        }

        self::assertSame(Conversation::DERIVED, $this->conversations->status);
        self::assertSame([['origin' => 'facebook', 'status' => 'derived', 'externalId' => 'fb_77']], $this->created);
        self::assertSame([], $this->sent);
        self::assertSame(1, $this->notices);
    }

    public function testADerivedConversationStaysSilent(): void
    {
        $this->conversations->status = Conversation::DERIVED;

        $this->handler($this->answer([]))->handle($this->event('m1'));

        self::assertSame(0, $this->asked);
        self::assertSame([], $this->sent);
        self::assertCount(1, $this->conversations->messages);
    }

    public function testAFailedSendIsRepeatedWithoutAskingTheAgentAgain(): void
    {
        $handler = $this->handler($this->answer(['name' => 'Camila'], true));
        $this->metaStatus = 500;
        try {
            $handler->handle($this->event('m1'));
            self::fail('expected a failure');
        } catch (ChannelEventFailedException $e) {
            self::assertFalse($e->permanent);
        }

        $this->metaStatus = 200;
        $handler->handle($this->event('m1'));

        self::assertSame(1, $this->asked);
        self::assertCount(1, $this->sent);
        self::assertSame(Conversation::DERIVED, $this->conversations->status);
    }

    public function testAfterTheDailyLimitOrTheWindowNothingIsSent(): void
    {
        $this->gateway->agentConfig['dailyLimit'] = 0;
        $this->handler($this->answer([]))->handle($this->event('m1'));
        self::assertSame(Conversation::DERIVED, $this->conversations->status);

        $this->setUp();
        $this->handler($this->answer([]))->handle($this->event('m2', time() - 90000));

        self::assertSame(0, $this->asked);
        self::assertSame([], $this->sent);
        self::assertSame(Conversation::DERIVED, $this->conversations->status);
    }

    public function testTheShapeOfTheAnswerIsChecked(): void
    {
        self::assertNull(AgentReply::parse('{"respuesta":"Hola","datos":{},"resumen":"","derivar":"no"}'));
        self::assertNull(AgentReply::parse('{"respuesta":"","datos":{},"resumen":"","derivar":false}'));
        self::assertNotNull(AgentReply::parse("```json\n" . $this->answer([]) . "\n```"));
    }

    /** @param array<string, string> $data */
    private function answer(array $data, bool $handOff = false): string
    {
        return (string) json_encode(['respuesta' => 'Hola', 'datos' => (object) $data, 'resumen' => '', 'derivar' => $handOff]);
    }

    private function event(string $mid, ?int $time = null): ChannelEvent
    {
        return new ChannelEvent('e-' . $mid, 'message', 'page', 'fb:77', [
            'sender_id' => '77', 'mid' => $mid, 'text' => 'Hola', 'timestamp' => $time ?? time(),
        ], 1);
    }

    private function handler(string $answer): MessageHandler
    {
        $agent = $this->createMock(AgentCompletionInterface::class);
        $agent->method('complete')->willReturnCallback(function () use ($answer): string {
            $this->asked++;

            return $answer;
        });
        $http = $this->createMock(HttpCallerInterface::class);
        $http->method('send')->willReturnCallback(function (OutboundRequest $request): OutboundResponse {
            if ($this->metaStatus !== 200) {
                return new OutboundResponse($this->metaStatus, '', 1, body: '{}');
            }
            $this->sent[] = json_decode((string) $request->body, true)['message']['text'];

            return new OutboundResponse(200, '', 1, body: '{}');
        });
        $text = static fn (string $name): FieldDefinition => new FieldDefinition($name, $name, FieldType::String, FieldVisibility::Standard);
        $entities = $this->createMock(EntityMetaProviderInterface::class);
        $entities->method('has')->willReturn(true);
        $entities->method('get')->willReturn(new EntityMeta('Prospect', 'xplaya_prospect', true, true, [
            $text('externalId'), $text('name'), $text('district'), $text('origin'), $text('status'),
        ], [], new Layout([], [])));
        $data = $this->createMock(DataAccessInterface::class);
        $data->method('list')->willReturnCallback(fn (): ResultCollection => $this->created === []
            ? new ResultCollection([], 0)
            : new ResultCollection([['id' => 'r1'] + $this->created[0]], 1));
        $data->method('create')->willReturnCallback(function (string $type, array $values): string {
            $this->created[] = $values;

            return 'r1';
        });
        $notices = $this->createMock(NotificationGatewayInterface::class);
        $notices->method('userIdsInTeams')->willReturn([]);
        $notices->method('userIdsInRoles')->willReturn([]);
        $notices->method('receivingUserIds')->willReturnArgument(0);
        $notices->method('insert')->willReturnCallback(function (): bool {
            $this->notices++;

            return true;
        });
        $credentials = $this->createMock(ServiceCredentialGatewayInterface::class);
        $credentials->method('findRoleIds')->willReturn(['r']);

        return new MessageHandler(
            $this->gateway,
            $this->conversations,
            $agent,
            new OpenSslSecretCipher('x'),
            new GraphClient($http),
            $entities,
            new ChannelActor($this->gateway, $credentials),
            new LeadStore($data),
            new Notifier($notices, $this->createMock(IdGeneratorInterface::class)),
        );
    }
}
