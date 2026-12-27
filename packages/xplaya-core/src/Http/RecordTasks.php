<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\ActionAudience;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\MatrixValue;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;

/**
 * The tasks hanging from one record, for the section under its history.
 */
final class RecordTasks
{
    public const PAGE_SIZE = 10;

    /** The action button field of Task and the code of its button to complete it. */
    public const ACTION_FIELD = 'quickActions';
    public const COMPLETE_CODE = 'complete';

    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly DataAccessInterface $dataAccess,
        private readonly SystemSettingsAdministrator $systemSettings,
        private readonly GlobalPermissionResolver $globalPermissions,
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
        $locked = $this->dataAccess->lockedIds('Task', array_map(static fn (array $row): string => (string) $row['id'], $result->rows));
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
                'done' => ($row['status'] ?? null) === 'completed',
                'complete' => in_array((string) $row['id'], $locked, true) && !$actor->isPlatformAdmin ? null : $this->completeButton($row, $actor),
            ];
        }

        $creatable = $this->dataAccess->creatableFieldNames('Task', $actor);

        return [
            'entries' => $entries,
            'total' => $result->total,
            'canCreate' => in_array('parentType', $creatable, true) && in_array('parentId', $creatable, true),
        ];
    }

    /**
     * The label of the pending button that completes this task, when the
     * actor may press it.
     *
     * @param array<string, mixed> $row
     */
    private function completeButton(array $row, UserContext $actor): ?string
    {
        $label = null;
        foreach (MatrixValue::decode($row[self::ACTION_FIELD] ?? null) as $button) {
            if (($button[MatrixColumn::ACTION_SELECTED] ?? false) === true) {
                return null;
            }
            if (($button[MatrixColumn::ACTION_CODE] ?? null) !== self::COMPLETE_CODE) {
                continue;
            }
            $who = $button[MatrixColumn::ACTION_WHO] ?? null;
            $allowed = is_string($who) && $who !== ''
                ? ActionAudience::allows($actor, $who)
                : $this->globalPermissions->grants($actor, GlobalPermission::ActionAnswer);
            if ($allowed) {
                $label = (string) ($button[MatrixColumn::ACTION_LABEL] ?? self::COMPLETE_CODE);
            }
        }

        return $label;
    }
}
