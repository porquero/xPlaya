<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation\Support;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Automation\ActionRunner;
use Xplaya\Core\Access\Automation\AutomationEngine;
use Xplaya\Core\Access\Automation\AutomationRuleParser;
use Xplaya\Core\Access\Automation\ChangeKind;
use Xplaya\Core\Access\Automation\ConditionEvaluator;
use Xplaya\Core\Access\Automation\RecordChange;
use Xplaya\Core\Access\Automation\RecordLookup;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\RowMapper;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Infrastructure\Formula\SymfonyFormulaEvaluator;

/**
 * Wires a real AutomationEngine, real parser, real condition evaluator and the
 * REAL expression evaluator (so formulas are exercised, not faked) around
 * in-memory stand-ins for everything that touches data.
 *
 * Nothing here needs a database: the unit suite runs in a fraction of a second.
 */
abstract class AutomationTestCase extends TestCase
{
    protected FakeEntityMetas $metas;
    protected FakeDataAccess $data;
    protected InMemoryRuleGateway $rules;
    protected InMemoryRunGateway $runs;
    protected SymfonyFormulaEvaluator $expressions;
    protected AutomationEngine $engine;
    protected CountingTransactions $transactions;

    protected function setUp(): void
    {
        $this->metas = FakeEntityMetas::standard();
        $this->data = new FakeDataAccess();
        $this->rules = new InMemoryRuleGateway();
        $this->runs = new InMemoryRunGateway();
        $this->transactions = new CountingTransactions();
        $this->expressions = new SymfonyFormulaEvaluator($this->createStub(EntityGatewayInterface::class), $this->metas, new RowMapper());

        $this->engine = $this->buildEngine();
    }

    protected function buildEngine(int $maxActions = 500, int $maxRelatedRecords = 500): AutomationEngine
    {
        $ids = new class implements IdGeneratorInterface {
            private int $n = 0;

            public function generate(): string
            {
                return 'run-' . (++$this->n);
            }
        };

        $system = new class implements SystemActorProviderInterface {
            public function actor(): UserContext
            {
                return new UserContext('user-system', ['role-system'], [], UserType::Service);
            }
        };

        return new AutomationEngine(
            $this->rules,
            $this->runs,
            $this->metas,
            $system,
            $ids,
            new AutomationRuleParser(),
            new ConditionEvaluator($this->expressions),
            new ActionRunner($this->data, $this->data, $this->metas, $this->expressions, $maxActions, $maxRelatedRecords),
            $this->transactions,
            new RecordLookup($this->data, $this->metas),
        );
    }

    /**
     * @param array<string, mixed> $after
     */
    protected function created(string $entity, string $id, array $after, string $key = 'k1'): RecordChange
    {
        return new RecordChange($entity, $id, ChangeKind::Created, null, $after + ['id' => $id], $key);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    protected function updated(string $entity, string $id, array $before, array $after, string $key = 'k1'): RecordChange
    {
        return new RecordChange($entity, $id, ChangeKind::Updated, $before + ['id' => $id], $after + ['id' => $id], $key);
    }

    /**
     * @param array<string, mixed> $before
     */
    protected function deleted(string $entity, string $id, array $before, string $key = 'k1'): RecordChange
    {
        return new RecordChange($entity, $id, ChangeKind::Deleted, $before + ['id' => $id], null, $key);
    }
}
