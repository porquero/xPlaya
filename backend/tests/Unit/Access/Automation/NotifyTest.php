<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use Xplaya\Core\Access\Automation\ActionRunner;
use Xplaya\Core\Access\Automation\AutomationEngine;
use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Automation\AutomationRuleParser;
use Xplaya\Core\Access\Automation\AutomationRuleValidator;
use Xplaya\Core\Access\Automation\ConditionEvaluator;
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;
use Xplaya\Core\Access\Automation\RecordLookup;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\MailSenderInterface;
use Xplaya\Core\Access\Contract\NotificationGatewayInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Notification\EmailDispatcher;
use Xplaya\Core\Access\Notification\Notifier;
use Xplaya\Core\Access\Notification\NotificationRow;
use Xplaya\Core\Access\Notification\PendingEmail;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Tests\Unit\Access\Automation\Support\AutomationTestCase;

/** The notify action puts notices in inboxes through the real parser, engine and notifier, and the dispatcher sends their e-mails. */
final class NotifyTest extends AutomationTestCase
{
    private InMemoryNotices $notices;

    protected function setUp(): void
    {
        parent::setUp();

        $this->notices = new InMemoryNotices();
        $ids = new class implements IdGeneratorInterface {
            private int $n = 0;

            public function generate(): string
            {
                return 'n-' . (++$this->n);
            }
        };
        $system = new class implements SystemActorProviderInterface {
            public function actor(): UserContext
            {
                return new UserContext('user-system', ['role-system'], [], UserType::Service);
            }
        };

        $this->engine = new AutomationEngine(
            $this->rules, $this->runs, $this->metas, $system, $ids,
            new AutomationRuleParser(),
            new ConditionEvaluator($this->expressions),
            new ActionRunner($this->data, $this->data, $this->metas, $this->expressions, 500, 500, null, null, new Notifier($this->notices, $ids)),
            $this->transactions,
            new RecordLookup($this->data, $this->metas),
        );

        $this->data->rows['Task'] = ['v1' => ['name' => 'T', 'status' => 'Open', 'assignedUserId' => 'u-ana']];
        $this->notices->people = ['u-ana', 'u-beto', 'u-carla'];
        $this->notices->teams = ['t1' => ['u-beto', 'u-carla']];
    }

    /** @param array<string, mixed> $action */
    private function fire(array $action, string $key = 'k1', ?string $assigned = 'u-ana'): void
    {
        $this->rules->add(['name' => 'Avisar', 'entityName' => 'Task', 'event' => 'afterUpdate', 'actions' => [['type' => 'notify'] + $action]]);
        $this->engine->run($this->updated('Task', 'v1', ['status' => 'Open', 'assignedUserId' => 'u-ana'], ['status' => 'Done', 'assignedUserId' => $assigned], $key), AutomationMode::Atomic);
    }

    public function test_it_notifies_the_assigned_person_and_a_team_once_each(): void
    {
        $this->fire(['to' => ['assigned' => true, 'teams' => ['t1'], 'users' => ['u-ana']], 'title' => 'Tarea hecha', 'text' => 'Revisa.']);

        self::assertEqualsCanonicalizing(['u-ana', 'u-beto', 'u-carla'], array_column($this->notices->rows, 'user'));
        self::assertSame('Tarea hecha', $this->notices->rows[0]['title']);
        self::assertSame('Task', $this->notices->rows[0]['entity']);
        self::assertSame('v1', $this->notices->rows[0]['record']);
    }

    public function test_the_same_firing_never_notifies_twice(): void
    {
        $this->fire(['to' => ['assigned' => true], 'title' => 'X'], 'same');
        $this->engine->run($this->updated('Task', 'v1', ['status' => 'Open', 'assignedUserId' => 'u-ana'], ['status' => 'Done', 'assignedUserId' => 'u-ana'], 'same'), AutomationMode::Atomic);

        self::assertCount(1, $this->notices->rows);
    }

    public function test_a_formula_gives_the_title_and_the_people(): void
    {
        $this->fire(['to' => ['usersFormula' => 'assignedUserId'], 'titleFormula' => '"Tarea " ~ status']);

        self::assertSame('Tarea Done', $this->notices->rows[0]['title']);
        self::assertSame('u-ana', $this->notices->rows[0]['user']);
    }

    public function test_nobody_to_tell_is_not_an_error(): void
    {
        $this->fire(['to' => ['assigned' => true], 'title' => 'X'], 'k1', null);

        self::assertSame([], $this->notices->rows);
    }

    public function test_unknown_people_are_skipped(): void
    {
        $this->fire(['to' => ['users' => ['u-ana', 'fantasma']], 'title' => 'X']);

        self::assertSame(['u-ana'], array_column($this->notices->rows, 'user'));
    }

    public function test_email_is_queued_only_when_asked(): void
    {
        $this->fire(['to' => ['users' => ['u-ana']], 'title' => 'A', 'email' => true], 'k1');
        $this->fire(['to' => ['users' => ['u-beto']], 'title' => 'B'], 'k2');

        $byUser = array_column($this->notices->rows, 'email', 'user');
        self::assertSame('pending', $byUser['u-ana']);
        self::assertSame('none', $byUser['u-beto']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidActions(): iterable
    {
        yield 'sin destinatarios' => [['title' => 'X']];
        yield 'destinatarios vacíos' => [['to' => [], 'title' => 'X']];
        yield 'clave desconocida' => [['to' => ['todos' => true], 'title' => 'X']];
        yield 'sin título' => [['to' => ['assigned' => true]]];
        yield 'título y fórmula' => [['to' => ['assigned' => true], 'title' => 'X', 'titleFormula' => '"X"']];
        yield 'texto y fórmula' => [['to' => ['assigned' => true], 'title' => 'X', 'text' => 'a', 'formula' => '"a"']];
        yield 'ids mal formados' => [['to' => ['users' => 'u1'], 'title' => 'X']];
        yield 'email no booleano' => [['to' => ['assigned' => true], 'title' => 'X', 'email' => 'si']];
        yield 'fórmula inválida' => [['to' => ['assigned' => true], 'titleFormula' => 'campoQueNoExiste +']];
    }

    /** @param array<string, mixed> $action */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidActions')]
    public function test_a_badly_formed_action_is_refused(array $action): void
    {
        try {
            [$conditions, $actions] = (new AutomationRuleParser())->parseDefinition([], [['type' => 'notify'] + $action]);
            (new AutomationRuleValidator($this->metas, $this->expressions))->validate('Task', 'afterUpdate', AutomationMode::Atomic, $conditions, $actions);
        } catch (InvalidAutomationRuleException $e) {
            self::assertNotEmpty($e->issues);

            return;
        }
        self::fail('La regla debía rechazarse.');
    }

    public function test_the_dispatcher_sends_retries_and_gives_up(): void
    {
        $this->fire(['to' => ['users' => ['u-ana']], 'title' => 'Hola', 'text' => 'Detalle', 'email' => true]);
        $mail = new class implements MailSenderInterface {
            /** @var list<array{0: string, 1: string, 2: string}> */
            public array $sent = [];

            public bool $fail = false;

            public function send(string $toAddress, string $toName, string $subject, string $text): void
            {
                if ($this->fail) {
                    throw new \RuntimeException('servidor caído');
                }
                $this->sent[] = [$toAddress, $subject, $text];
            }
        };
        $dispatcher = new EmailDispatcher($this->notices, $mail, 'https://crm.ejemplo.cl/');

        $mail->fail = true;
        self::assertSame(['sent' => 0, 'retry' => 1, 'dead' => 0], $dispatcher->dispatch());
        self::assertSame('failed', $this->notices->rows[0]['email']);
        self::assertSame(60, $this->notices->lastDelay);

        $mail->fail = false;
        $this->notices->makeDue();
        self::assertSame(['sent' => 1, 'retry' => 0, 'dead' => 0], $dispatcher->dispatch());
        self::assertSame('Hola', $mail->sent[0][1]);
        self::assertSame("Detalle\n\nhttps://crm.ejemplo.cl/entities/Task/v1", $mail->sent[0][2]);

        // after the last wait the next failure is final
        $this->notices->rows[0]['email'] = 'failed';
        $this->notices->rows[0]['attempts'] = 6;
        $this->notices->makeDue();
        $mail->fail = true;
        self::assertSame(['sent' => 0, 'retry' => 0, 'dead' => 1], $dispatcher->dispatch());
        self::assertSame('dead', $this->notices->rows[0]['email']);
    }
}

/** In-memory notice store for the tests. */
final class InMemoryNotices implements NotificationGatewayInterface
{
    /** @var list<array<string, mixed>> */
    public array $rows = [];

    /** @var list<string> */
    public array $people = [];

    /** @var array<string, list<string>> */
    public array $teams = [];

    public int $lastDelay = 0;

    public function insert(string $id, string $userId, string $title, ?string $body, ?string $entityName, ?string $recordId, ?string $ruleId, string $idempotencyKey, bool $sendEmail): bool
    {
        foreach ($this->rows as $r) {
            if ($r['key'] === $idempotencyKey) {
                return false;
            }
        }
        $this->rows[] = ['id' => $id, 'user' => $userId, 'title' => $title, 'body' => $body, 'entity' => $entityName, 'record' => $recordId, 'key' => $idempotencyKey,
            'email' => $sendEmail ? 'pending' : 'none', 'attempts' => 0, 'due' => true, 'read' => false];

        return true;
    }

    public function receivingUserIds(array $userIds): array
    {
        return array_values(array_intersect($userIds, $this->people));
    }

    public function userIdsInTeams(array $teamIds): array
    {
        return array_merge([], ...array_map(fn (string $t): array => $this->teams[$t] ?? [], $teamIds));
    }

    public function userIdsInRoles(array $roleIds): array
    {
        return [];
    }

    public function forUser(string $userId, bool $onlyUnread, int $limit, int $offset): array
    {
        return array_values(array_map(
            static fn (array $r): NotificationRow => new NotificationRow($r['id'], $r['title'], $r['body'], $r['entity'], $r['record'], $r['read'], '2026-01-01'),
            array_filter($this->rows, static fn (array $r): bool => $r['user'] === $userId && (!$onlyUnread || !$r['read'])),
        ));
    }

    public function countForUser(string $userId, bool $onlyUnread): int
    {
        return count($this->forUser($userId, $onlyUnread, 1000, 0));
    }

    public function markRead(string $userId, ?array $ids): void
    {
        foreach ($this->rows as &$r) {
            if ($r['user'] === $userId && ($ids === null || in_array($r['id'], $ids, true))) {
                $r['read'] = true;
            }
        }
    }

    public function claimEmailsDue(int $limit, int $lockSeconds): array
    {
        $out = [];
        foreach ($this->rows as &$r) {
            if (in_array($r['email'], ['pending', 'failed'], true) && $r['due']) {
                $r['email'] = 'sending';
                ++$r['attempts'];
                $out[] = new PendingEmail($r['id'], $r['user'] . '@ejemplo.cl', $r['user'], $r['title'], $r['body'], $r['entity'], $r['record'], $r['attempts']);
            }
        }

        return $out;
    }

    public function makeDue(): void
    {
        foreach ($this->rows as &$r) {
            $r['due'] = true;
        }
    }

    public function markEmailSent(string $id): void
    {
        $this->set($id, 'sent');
    }

    public function markEmailFailed(string $id, string $error, int $delaySeconds): void
    {
        $this->lastDelay = $delaySeconds;
        $this->set($id, 'failed');
    }

    public function markEmailDead(string $id, string $error): void
    {
        $this->set($id, 'dead');
    }

    public function purgeRead(int $days): int
    {
        return 0;
    }

    private function set(string $id, string $status): void
    {
        foreach ($this->rows as &$r) {
            if ($r['id'] === $id) {
                $r['email'] = $status;
            }
        }
    }
}
