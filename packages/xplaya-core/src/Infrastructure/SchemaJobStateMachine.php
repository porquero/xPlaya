<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure;

use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\MarkingStore\MethodMarkingStore;
use Symfony\Component\Workflow\StateMachine;
use Symfony\Component\Workflow\Transition;
use Xplaya\Core\Access\SchemaJob;

/**
 * The real Symfony\Component\Workflow state machine behind a schema job's
 * status (docs/10 §8). Built here, wired programmatically rather than via
 * framework.yaml's `workflows:` config, so the container never has to know
 * this exists - SchemaGateway is the only caller, and only it ever hands
 * out a SchemaJob object to transition.
 *
 * "failed" is terminal (docs/10 §6, CLAUDE.md): notice there is no
 * transition out of it. Once a job fails, this state machine itself
 * refuses to move it anywhere else - recovery is the administrator
 * starting a *new* job (a fresh call to changeFieldType()), never
 * resuscitating a failed one.
 */
final class SchemaJobStateMachine
{
    private StateMachine $machine;

    public function __construct()
    {
        // Positional constructor arguments throughout this method: exact
        // parameter names for Definition/MethodMarkingStore are not
        // something I can verify by execution in this sandbox (docs/06,
        // verification note for this phase), so this relies only on
        // argument ORDER, which is the part of the public API a minor
        // version is far less likely to break.
        $definition = new Definition(
            ['pending', 'running', 'applied', 'failed'],
            [
                new Transition('start', 'pending', 'running'),
                new Transition('complete', 'running', 'applied'),
                new Transition('fail', ['pending', 'running'], 'failed'),
            ],
        );

        // true = single-state marking (a job has exactly one status, never
        // several places lit at once); 'status' = the SchemaJob accessor
        // pair this reads/writes (getStatus()/setStatus()).
        $this->machine = new StateMachine($definition, new MethodMarkingStore(true, 'status'));
    }

    public function canStart(SchemaJob $job): bool
    {
        return $this->machine->can($job, 'start');
    }

    public function start(SchemaJob $job): void
    {
        $this->apply($job, 'start');
    }

    public function canComplete(SchemaJob $job): bool
    {
        return $this->machine->can($job, 'complete');
    }

    public function complete(SchemaJob $job): void
    {
        $this->apply($job, 'complete');
    }

    public function canFail(SchemaJob $job): bool
    {
        return $this->machine->can($job, 'fail');
    }

    public function fail(SchemaJob $job): void
    {
        $this->apply($job, 'fail');
    }

    private function apply(SchemaJob $job, string $transition): void
    {
        if (!$this->machine->can($job, $transition)) {
            throw new \LogicException(sprintf(
                'Schema job "%s" cannot transition "%s" from its current status "%s" (docs/10 §8). '
                . 'This is not a race to retry - it means something already changed this job in a way '
                . 'that made the requested transition invalid.',
                $job->id,
                $transition,
                $job->getStatus(),
            ));
        }

        $this->machine->apply($job, $transition);
    }
}
