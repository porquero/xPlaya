<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\ActivityEntry;
use Xplaya\Core\Access\ActivityLog;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\SystemRecords;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;

/**
 * El historial de un registro tal como lo muestra la columna de la derecha,
 * compartido por el detalle y por la edición de una entidad que abre directo
 * en edición. Llegar acá ya significa que el actor puede leer el registro.
 */
final class ActivityFeed
{
    public const PAGE_SIZE = 20;
    private const MAX = 200;

    public function __construct(
        private readonly ActivityLog $activityLog,
        private readonly DataAccessInterface $dataAccess,
        private readonly SystemSettingsAdministrator $systemSettings,
        private readonly AutomationRuleGatewayInterface $rules,
    ) {
    }

    /**
     * Null si la entidad lo tiene apagado. De un cambio solo se muestran los
     * campos que ESTE actor puede leer - $row ya llega sin los que no -, y un
     * cambio que no deja ninguno visible no se muestra.
     *
     * @param array<string, mixed> $row
     * @return ?array{entries: array<int, array<string, mixed>>, limit: int, hasMore: bool}
     */
    public function build(EntityMeta $meta, string $type, string $id, array $row, UserContext $actor, int $limit = self::PAGE_SIZE): ?array
    {
        if (!$meta->recordsHistory) {
            return null;
        }

        $limit = max(self::PAGE_SIZE, min($limit, self::MAX));
        $found = $this->activityLog->entriesFor($type, $id, $limit + 1);
        $hasMore = count($found) > $limit;

        $dateFormat = $this->systemSettings->getDateFormat();
        $timeFormat = $this->systemSettings->getTimeFormat();

        $actors = [];
        $ruleNames = [];
        $entries = [];
        foreach (array_slice($found, 0, $limit) as $entry) {
            $fields = [];
            if ($entry->kind === ActivityEntry::UPDATED) {
                $fields = array_values(array_filter(
                    $entry->changedFields,
                    static fn (string $name): bool => array_key_exists($name, $row),
                ));
                if ($fields === []) {
                    continue;
                }
            }

            $actors[$entry->actorUserId] ??= $this->actorLabel($entry->actorUserId, $actor);
            $raw = substr($entry->createdAt, 0, 19);
            $parts = explode(' ', $raw, 2);
            $when = $dateFormat->render($parts[0]) ?? $parts[0];
            if (isset($parts[1])) {
                $when .= ' ' . ($timeFormat->render($parts[1]) ?? $parts[1]);
            }

            $entries[] = [
                'id' => $entry->id,
                'kind' => $entry->kind,
                'canDelete' => $entry->kind === ActivityEntry::COMMENT && $entry->actorUserId === $actor->userId,
                'actor' => $actors[$entry->actorUserId],
                'ruleName' => $entry->ruleId === null ? null : ($ruleNames[$entry->ruleId] ??= $this->ruleName($entry->ruleId)),
                'body' => $entry->body,
                'fields' => $fields,
                'when' => $when,
            ];
        }

        return ['entries' => $entries, 'limit' => $limit, 'hasMore' => $hasMore];
    }

    /** El nombre de la regla que escribió una entrada, o null si ya no existe. */
    private function ruleName(string $ruleId): ?string
    {
        $rule = $this->rules->find($ruleId);

        return $rule === null ? null : (string) $rule['name'];
    }

    private function actorLabel(string $userId, UserContext $actor): string
    {
        if ($userId === SystemRecords::USER_ID) {
            return 'Sistema';
        }

        try {
            $user = $this->dataAccess->find('User', $userId, $actor);
        } catch (AccessException) {
            $user = null;
        }

        return (string) ($user['name'] ?? $userId);
    }
}
