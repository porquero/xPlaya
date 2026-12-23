<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Channel\AgentConfig;
use Xplaya\Core\Access\Channel\AgentPrompt;
use Xplaya\Core\Access\Channel\AgentReply;
use Xplaya\Core\Access\Channel\ChannelEventFailedException;
use Xplaya\Core\Access\Channel\Conversation;
use Xplaya\Core\Access\Channel\LeadConfig;
use Xplaya\Core\Access\Contract\AgentCompletionInterface;
use Xplaya\Core\Access\Contract\ChannelGatewayInterface;
use Xplaya\Core\Access\Contract\ConversationGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;

/** The automatic agent: its settings, a trial without sending anything, and the conversations. */
final class AgentAdministrator
{
    private const MAX_INSTRUCTIONS = 12000;

    public function __construct(
        private readonly ChannelGatewayInterface $gateway,
        private readonly ConversationGatewayInterface $conversations,
        private readonly AgentCompletionInterface $agent,
        private readonly EntityMetaProviderInterface $entities,
        private readonly AgentPrompt $prompt = new AgentPrompt(),
    ) {
    }

    public function config(): AgentConfig
    {
        return AgentConfig::fromArray($this->gateway->agentConfig());
    }

    public function destination(): LeadConfig
    {
        return LeadConfig::fromArray($this->gateway->leadConfig());
    }

    /**
     * Values the forms can leave empty but the messages need.
     *
     * @return list<string> keys of the values missing in the destination
     */
    public function missingValues(): array
    {
        $config = $this->destination();
        $missing = [];
        foreach (['originFacebook' => 'origin', 'originInstagram' => 'origin', 'statusDerived' => 'status'] as $key => $data) {
            if (isset($config->fields[$data]) && ($config->values[$key] ?? '') === '') {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /** @return array<string, string> */
    public function people(): array
    {
        return $this->conversations->people();
    }

    /** @return list<Conversation> */
    public function recent(): array
    {
        return $this->conversations->recent(30);
    }

    public function reactivate(string $conversationId): void
    {
        $this->conversations->setStatus($conversationId, Conversation::BY_AGENT);
    }

    /** @return list<string> problems; nothing is saved unless there are none */
    public function save(AgentConfig $config): array
    {
        $problems = [];
        if (AgentConfig::isUntouchedTemplate($config->instructions)) {
            $config = AgentConfig::fromArray(['instructions' => ''] + $config->toArray());
        } elseif (AgentConfig::hasBlanks($config->instructions)) {
            $problems[] = 'Completa o borra las líneas de las instrucciones que todavía tienen campos entre corchetes.';
        }
        if (mb_strlen($config->instructions) > self::MAX_INSTRUCTIONS) {
            $problems[] = sprintf('Las instrucciones no pueden pasar de %d caracteres.', self::MAX_INSTRUCTIONS);
        }
        if (preg_match('/^[\w.\/:-]{1,80}$/', $config->model) !== 1) {
            $problems[] = 'Escribe el identificador del modelo, sin espacios.';
        }
        if (!in_array($config->effort, AgentConfig::EFFORTS, true)) {
            $problems[] = 'El esfuerzo no es válido.';
        }
        if ($config->dailyLimit < 1 || $config->dailyLimit > 100000) {
            $problems[] = 'El tope diario es un número entre 1 y 100000.';
        }
        if ($config->notifyUserId !== '' && !isset($this->people()[$config->notifyUserId])) {
            $problems[] = 'Elige a una persona activa para el aviso.';
        }
        if ($config->isReady() && $config->notifyUserId === '') {
            $problems[] = 'Indica a quién avisar cuando haya que derivar.';
        }
        if ($problems === []) {
            $this->gateway->saveAgentConfig($config->toArray());
        }

        return $problems;
    }

    /**
     * Asks the agent about one message with the saved settings. Saves and sends nothing.
     *
     * @return array{reply: ?AgentReply, values: array<string, string>, problem: ?string}
     */
    public function test(string $message): array
    {
        $none = ['reply' => null, 'values' => []];
        $agent = $this->config();
        $destination = $this->destination();
        if (!$agent->isReady() || !$destination->isComplete() || !$this->entities->has($destination->entityType)) {
            return $none + ['problem' => 'Guarda primero las instrucciones del agente y el destino de los registros.'];
        }
        if (trim($message) === '') {
            return $none + ['problem' => 'Escribe un mensaje de ejemplo.'];
        }
        $meta = $this->entities->get($destination->entityType);
        try {
            $raw = $this->agent->complete(
                $this->prompt->system($agent, $destination, $meta),
                [['role' => 'user', 'content' => trim($message)]],
                $this->prompt->schema($destination, $meta),
                $agent->model,
                $agent->effort,
            );
        } catch (ChannelEventFailedException $e) {
            return $none + ['problem' => $e->getMessage()];
        }
        $reply = AgentReply::parse($raw);
        if ($reply === null) {
            return $none + ['problem' => 'La IA no devolvió una respuesta válida. Con un mensaje real se derivaría sin guardar datos.'];
        }

        return ['reply' => $reply, 'values' => $this->prompt->values($reply, $destination, $meta), 'problem' => null];
    }
}
