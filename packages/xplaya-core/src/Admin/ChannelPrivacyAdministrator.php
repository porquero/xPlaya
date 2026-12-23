<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Channel\Conversation;
use Xplaya\Core\Access\Channel\IncomingEvent;
use Xplaya\Core\Access\Channel\LeadConfig;
use Xplaya\Core\Access\Channel\PhoneNumber;
use Xplaya\Core\Access\Contract\ChannelGatewayInterface;
use Xplaya\Core\Access\Contract\ConversationGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\DataPrivacyInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;

/**
 * What a person can ask about the data the channels keep: forget it, and purge
 * it with time. Message text is never written to any log.
 */
final class ChannelPrivacyAdministrator
{
    public const RETENTION_DAYS = 90;

    /** What says nothing about the person. */
    private const NOT_PERSONAL = ['campaign', 'origin', 'status'];

    public function __construct(
        private readonly ChannelGatewayInterface $gateway,
        private readonly ConversationGatewayInterface $conversations,
        private readonly EntityMetaProviderInterface $entities,
        private readonly DataAccessInterface $dataAccess,
        private readonly DataPrivacyInterface $privacy,
        private readonly SchemaSynchronizer $schema,
    ) {
    }

    public function destination(): LeadConfig
    {
        return LeadConfig::fromArray($this->gateway->leadConfig());
    }

    /** @return list<Conversation> */
    public function conversations(): array
    {
        return $this->conversations->recent(30);
    }

    /**
     * Records of the destination entity with that external identifier, email or phone.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $term, UserContext $admin): array
    {
        $config = $this->destination();
        $term = trim($term);
        if ($term === '' || !$this->entities->has($config->entityType)) {
            return [];
        }
        $tries = [[$config->externalIdField, $term]];
        if (isset($config->fields['email'])) {
            $tries[] = [$config->fields['email'], $term];
        }
        if (isset($config->fields['phone'])) {
            $tries[] = [$config->fields['phone'], PhoneNumber::normalize($term, $config->countryCode)];
        }

        $found = [];
        foreach ($tries as [$field, $value]) {
            foreach ($this->dataAccess->list($config->entityType, new QueryCriteria(filters: [$field => $value], limit: 20), $admin)->rows as $row) {
                $found[(string) $row['id']] = $row;
            }
        }

        return array_values($found);
    }

    /**
     * Anonymizes the record and forgets the history; with $delete, the record
     * is also removed.
     *
     * @return ?string what could not be done
     */
    public function erasePerson(string $recordId, bool $delete, UserContext $admin): ?string
    {
        $config = $this->destination();
        if (!$this->entities->has($config->entityType)) {
            return 'Falta configurar el destino de los registros.';
        }
        $row = $this->dataAccess->find($config->entityType, $recordId, $admin);
        if ($row === null) {
            return 'Ese registro ya no existe.';
        }
        $externalId = (string) ($row[$config->externalIdField] ?? '');

        $personal = array_diff_key($config->fields, array_flip(self::NOT_PERSONAL));
        foreach (array_unique([...array_values($personal), ...array_values($config->questions), $config->externalIdField]) as $field) {
            $this->schema->markPersonalData($config->entityType, $field);
        }
        $this->privacy->anonymizePersonalData($config->entityType, $recordId, $admin);

        if (preg_match('/^(fb|ig)_(.+)$/', $externalId, $match) === 1) {
            $this->forget($match[1] === 'ig' ? IncomingEvent::PLATFORM_INSTAGRAM : IncomingEvent::PLATFORM_PAGE, $match[2]);
        }

        if ($delete) {
            try {
                $this->dataAccess->delete($config->entityType, $recordId, $admin);
            } catch (AccessException) {
                return 'Los datos se anonimizaron, pero el registro no se pudo borrar (puede estar bloqueado).';
            }
        }

        return null;
    }

    /** The history of one conversation and, if it has one, its record. */
    public function eraseConversation(string $conversationId, bool $delete, UserContext $admin): ?string
    {
        $conversation = $this->conversations->find($conversationId);
        if ($conversation === null) {
            return 'Esa conversación ya no existe.';
        }
        $problem = null;
        $destination = $this->destination()->entityType;
        // A record removed by hand leaves only the history to forget.
        if ($conversation->recordId !== null && $this->entities->has($destination)
            && $this->dataAccess->find($destination, $conversation->recordId, $admin) !== null) {
            $problem = $this->erasePerson($conversation->recordId, $delete, $admin);
        }
        $this->forget($conversation->platform, $conversation->senderId);

        return $problem;
    }

    /** @return int items emptied */
    public function purge(int $olderThanDays): int
    {
        return $this->gateway->purgeEvents($olderThanDays) + $this->conversations->purge($olderThanDays);
    }

    private function forget(string $platform, string $senderId): void
    {
        $this->conversations->erase($platform, $senderId);
        $this->gateway->eraseEvents(($platform === IncomingEvent::PLATFORM_INSTAGRAM ? 'ig:' : 'fb:') . $senderId);
    }
}
