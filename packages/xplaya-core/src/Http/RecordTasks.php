<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;

/**
 * The tasks hanging from one record, for the section under its history.
 */
final class RecordTasks
{
    public const PAGE_SIZE = 10;

    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly DataAccessInterface $dataAccess,
        private readonly SystemSettingsAdministrator $systemSettings,
    ) {
    }

    /**
     * Null when this record takes no tasks or the actor cannot read them.
     *
     * @return ?array{entries: array<int, array<string, mixed>>, total: int, canCreate: bool}
     */
    public function build(string $type, string $id, UserContext $actor): ?array
    {
        if ($type === 'Task' || !$this->entities->has('Task') || !ParentLinkOptions::accepts($type) || !$this->dataAccess->canReadAny('Task', $actor)) {
            return null;
        }

        try {
            $result = $this->dataAccess->list('Task', new QueryCriteria(
                filters: ['parentType' => $type, 'parentId' => $id],
                limit: self::PAGE_SIZE,
            ), $actor);
        } catch (AccessException) {
            return null;
        }

        $statuses = [];
        foreach ($this->entities->get('Task')->fieldByLogicalName('status')?->enumOptions ?? [] as $option) {
            $statuses[$option->value] = ['label' => $option->label, 'color' => $option->color];
        }

        $dateFormat = $this->systemSettings->getDateFormat();
        $assignees = [];
        $entries = [];
        foreach ($result->rows as $row) {
            $userId = (string) ($row['assignedUserId'] ?? '');
            if ($userId !== '' && !array_key_exists($userId, $assignees)) {
                try {
                    $user = $this->dataAccess->find('User', $userId, $actor);
                } catch (AccessException) {
                    $user = null;
                }
                $assignees[$userId] = $user === null ? null : (string) ($user['name'] ?? '');
            }

            $date = substr((string) ($row['dateEnd'] ?? ''), 0, 10);
            $status = (string) ($row['status'] ?? '');
            $entries[] = [
                'id' => (string) $row['id'],
                'name' => (string) ($row['name'] ?? $row['id']),
                'status' => $statuses[$status]['label'] ?? $status,
                'color' => $statuses[$status]['color'] ?? null,
                'dateEnd' => $date === '' ? null : ($dateFormat->render($date) ?? $date),
                'assignee' => $assignees[$userId] ?? null,
            ];
        }

        $creatable = $this->dataAccess->creatableFieldNames('Task', $actor);

        return [
            'entries' => $entries,
            'total' => $result->total,
            'canCreate' => in_array('parentType', $creatable, true) && in_array('parentId', $creatable, true),
        ];
    }
}
