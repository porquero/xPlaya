<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

use Xplaya\Core\Access\Contract\AgentCompletionInterface;
use Xplaya\Core\Access\Contract\ChannelGatewayInterface;
use Xplaya\Core\Access\Contract\ConversationGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;
use Xplaya\Core\Access\Notification\Notifier;
use Xplaya\Core\Access\UserContext;

/**
 * Answers one message: saves it, asks the agent, updates the person's record
 * and sends the answer. Whatever the agent cannot solve goes to a person, and
 * from then on it stays silent in that conversation.
 */
final class MessageHandler implements ChannelEventHandlerInterface
{
    private const HISTORY = 12;

    /** Meta's messaging window, with a margin. */
    private const WINDOW = 86400 - 60;

    private const MAX_PAGE_CHARS = 2000;
    private const MAX_INSTAGRAM_BYTES = 1000;

    public function __construct(
        private readonly ChannelGatewayInterface $gateway,
        private readonly ConversationGatewayInterface $conversations,
        private readonly AgentCompletionInterface $agent,
        private readonly SecretCipherInterface $cipher,
        private readonly GraphClient $graph,
        private readonly EntityMetaProviderInterface $entities,
        private readonly ChannelActor $actors,
        private readonly LeadStore $store,
        private readonly Notifier $notifier,
        private readonly AgentPrompt $prompt = new AgentPrompt(),
    ) {
    }

    public function kind(): string
    {
        return IncomingEvent::KIND_MESSAGE;
    }

    public function isReady(): bool
    {
        return AgentConfig::fromArray($this->gateway->agentConfig())->isReady()
            && LeadConfig::fromArray($this->gateway->leadConfig())->isComplete()
            && $this->gateway->encryptedPageToken() !== null;
    }

    public function handle(ChannelEvent $event): void
    {
        $senderId = (string) ($event->payload['sender_id'] ?? '');
        $text = (string) ($event->payload['text'] ?? '');
        $mid = (string) ($event->payload['mid'] ?? '');
        $time = (int) ($event->payload['timestamp'] ?? 0);
        if ($senderId === '' || $text === '' || $mid === '') {
            throw new ChannelEventFailedException('El evento no trae un mensaje que responder.', true);
        }

        $conversation = $this->conversations->open($event->platform, $senderId);
        $inKey = 'in:' . hash('sha256', $mid);
        $outKey = 'out:' . hash('sha256', $mid);
        $this->conversations->addInbound($conversation->id, $inKey, $text, $time);

        // An answer already written is only sent: the agent is not asked twice.
        $written = $this->conversations->reply($outKey);
        if ($written !== null) {
            if (!$written->sent) {
                $this->send($conversation, $written, $time);
            }

            return;
        }
        if ($conversation->status === Conversation::DERIVED) {
            return;
        }

        $agent = AgentConfig::fromArray($this->gateway->agentConfig());
        $config = LeadConfig::fromArray($this->gateway->leadConfig());
        if (!$this->entities->has($config->entityType)) {
            throw new ChannelEventFailedException('Falta configurar la entidad de destino y el mapeo.', true);
        }
        $actor = $this->actors->for($config->serviceUserId);
        if ($actor === null) {
            throw new ChannelEventFailedException('La credencial de servicio elegida ya no está activa.', true);
        }
        $meta = $this->entities->get($config->entityType);

        if (time() - $time > self::WINDOW || $this->conversations->repliesToday() >= $agent->dailyLimit) {
            $this->handOff($conversation, $event, $agent, $config, $actor);

            return;
        }

        try {
            $raw = $this->agent->complete(
                $this->prompt->system($agent, $config, $meta),
                $this->turns($this->conversations->history($conversation->id, $inKey, self::HISTORY)),
                $this->prompt->schema($config, $meta),
                $agent->model,
                $agent->effort,
            );
            $reply = AgentReply::parse($raw);
            if ($reply === null) {
                throw new ChannelEventFailedException('La IA no devolvió una respuesta válida; se derivó sin guardar datos.', true);
            }

            $values = $this->prompt->values($reply, $config, $meta)
                + $this->fixedValues($config, $conversation->platform);
            $record = $this->store->upsert($config, $actor, $conversation->externalId(), $values);
            if ($record->recordId !== null) {
                $this->conversations->setRecord($conversation->id, $record->recordId);
            }
        } catch (ChannelEventFailedException $e) {
            // With nothing left to try, a person has to take it.
            if ($e->permanent || $event->attempts >= ChannelEventProcessor::MAX_ATTEMPTS) {
                $this->handOff($conversation, $event, $agent, $config, $actor);
            }
            throw $e;
        }

        $answer = $reply->text;
        if (!$conversation->disclosed && trim($agent->disclosure) !== '') {
            $answer = trim($agent->disclosure) . "\n\n" . $answer;
        }
        $written = $this->conversations->addReply($conversation->id, $outKey, $answer);
        if ($reply->handOff) {
            $this->handOff($conversation, $event, $agent, $config, $actor);
        }
        $this->send($conversation, $written, $time);
    }

    private function send(Conversation $conversation, Reply $reply, int $time): void
    {
        if (time() - $time > self::WINDOW) {
            throw new ChannelEventFailedException('Pasaron 24 horas del mensaje: Meta ya no permite responderlo.', true);
        }
        $stored = $this->gateway->encryptedPageToken();
        $token = $stored === null ? null : $this->cipher->decrypt($stored);
        if ($token === null) {
            throw new ChannelEventFailedException('Falta el token de página, o hay que guardarlo de nuevo.', true);
        }
        $text = $conversation->platform === IncomingEvent::PLATFORM_INSTAGRAM
            ? mb_strcut($reply->text, 0, self::MAX_INSTAGRAM_BYTES)
            : mb_substr($reply->text, 0, self::MAX_PAGE_CHARS);

        $this->graph->post($this->gateway->settings()->graphVersion, 'me/messages', [
            'recipient' => ['id' => $conversation->senderId],
            'messaging_type' => 'RESPONSE',
            'message' => ['text' => $text],
        ], $token);
        $this->conversations->markSent($reply, $conversation->id);
    }

    private function handOff(Conversation $conversation, ChannelEvent $event, AgentConfig $agent, LeadConfig $config, UserContext $actor): void
    {
        $this->conversations->setStatus($conversation->id, Conversation::DERIVED);

        // The notice goes out even if the record cannot be touched.
        $recordId = $conversation->recordId;
        try {
            $recordId = $this->store->derive($config, $actor, $conversation->externalId(), $this->fixedValues($config, $conversation->platform)) ?? $recordId;
            if ($recordId !== null) {
                $this->conversations->setRecord($conversation->id, $recordId);
            }
        } catch (ChannelEventFailedException) {
        }

        if ($agent->notifyUserId !== '') {
            $this->notifier->notify(
                [$agent->notifyUserId],
                [],
                [],
                sprintf('Conversación por atender en %s', $conversation->platform === IncomingEvent::PLATFORM_INSTAGRAM ? 'Instagram' : 'Messenger'),
                'El asistente automático dejó de responder. Contesta tú desde la bandeja de Meta.',
                $recordId === null ? null : $config->entityType,
                $recordId,
                null,
                'channel:' . $event->id,
                true,
            );
        }
    }

    /** @return array<string, string> what the module itself writes */
    private function fixedValues(LeadConfig $config, string $platform): array
    {
        $values = [];
        $origin = $config->values[$platform === IncomingEvent::PLATFORM_INSTAGRAM ? 'originInstagram' : 'originFacebook'] ?? '';
        if (isset($config->fields['origin']) && $origin !== '') {
            $values[$config->fields['origin']] = $origin;
        }
        if (isset($config->fields['status']) && ($config->values['statusNew'] ?? '') !== '') {
            $values[$config->fields['status']] = $config->values['statusNew'];
        }

        return $values;
    }

    /**
     * The conversation has to start with the person.
     *
     * @param list<array{role: string, content: string}> $history
     * @return list<array{role: string, content: string}>
     */
    private function turns(array $history): array
    {
        while ($history !== [] && $history[0]['role'] !== 'user') {
            array_shift($history);
        }

        return $history;
    }
}
