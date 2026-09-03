<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * The state of an asynchronous schema operation (docs/10 §8). Today the
 * only thing that goes through this is a field type change: creating the
 * new column and backfilling it. "Contracting" - deprecating the old field
 * once the backfill is applied - is a separate, deliberate step and does
 * not get its own job.
 *
 * Failed is terminal by design (docs/10 §6): an ALTER TABLE/backfill gone
 * wrong is not something the system tries to undo on its own. Recovery is
 * an administrator re-running the same console command, which resumes
 * from the job's last_processed_id instead of starting over.
 *
 * The actual state transitions are enforced by a real
 * Symfony\Component\Workflow\StateMachine (Infrastructure/SchemaJobStateMachine)
 * - this enum is just the vocabulary shared between that machine and
 * SchemaSynchronizer, which never imports Symfony\Component\Workflow
 * itself (CLAUDE.md regla 13).
 */
enum SchemaJobStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Applied = 'applied';
    case Failed = 'failed';
}
