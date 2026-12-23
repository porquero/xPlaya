<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\MigrationGatewayInterface;
use Xplaya\Core\Access\Contract\SchemaLockInterface;
use Xplaya\Core\Access\Migration\ExpectedEffects;
use Xplaya\Core\Access\Migration\MigrationFailedException;
use Xplaya\Core\Access\Migration\MigrationFile;
use Xplaya\Core\Access\Migration\SqlStatementSplitter;

/**
 * Brings an existing database up to date with the .sql files of the
 * migrations folder: runs, in order, the ones this instance has not run yet,
 * and remembers which ones it ran (with a checksum, so a file edited after
 * the fact is noticed instead of silently ignored).
 *
 * What it does NOT do, because MariaDB does not allow it: undo. DDL commits
 * on its own, so a file that fails halfway leaves the statements before the
 * failing one applied. The runner stops at the first failure, records
 * nothing for that file and says which statement failed.
 */
final class MigrationRunner
{
    private const LOCK = 'xplaya.migrate';
    private const LOCK_SECONDS = 3600.0;

    public function __construct(
        private readonly MigrationGatewayInterface $gateway,
        private readonly SchemaLockInterface $lock,
        private readonly SqlStatementSplitter $splitter = new SqlStatementSplitter(),
    ) {
    }

    /** Call before waiting on a person: the next query still has to find the connection open. */
    public function allowLongIdle(): void
    {
        $this->gateway->allowLongIdle();
    }

    /**
     * Read-only view of where the instance stands.
     *
     * @return array{pending: list<MigrationFile>, applied: int, changed: list<string>, missing: list<string>}
     */
    public function status(string $directory): array
    {
        $this->gateway->ensureTable();
        $files = $this->files($directory);
        $applied = $this->gateway->applied();

        $pending = [];
        $changed = [];
        $seen = [];
        foreach ($files as $file) {
            $seen[$file->name] = true;
            if (!isset($applied[$file->name])) {
                $pending[] = $file;
            } elseif ($applied[$file->name] !== $file->checksum) {
                $changed[] = $file->name;
            }
        }

        return [
            'pending' => $pending,
            'applied' => count($applied),
            'changed' => $changed,
            'missing' => array_values(array_diff(array_keys($applied), array_keys($seen))),
        ];
    }

    /**
     * Marks files as already applied WITHOUT running them: for a database
     * that already has their effect (an existing instance the first time the
     * runner is used, or a new one installed from schema.sql).
     *
     * Before recording anything it checks the database really has what those
     * files create (their tables and added columns); if something is missing it
     * refuses, so a database that is behind never gets marked as up to date.
     *
     * @param string|null $upTo  Last file to mark, inclusive; null marks every pending one.
     * @param bool        $force Mark them even when the check finds something missing.
     *
     * @return list<string> The names marked.
     */
    public function baseline(string $directory, ?string $upTo = null, bool $force = false): array
    {
        return $this->locked(function () use ($directory, $upTo, $force): array {
            $this->gateway->ensureTable();
            $files = $this->files($directory);
            if ($upTo !== null && !in_array($upTo, array_map(static fn (MigrationFile $f): string => $f->name, $files), true)) {
                throw new MigrationFailedException(sprintf('No existe la migración "%s" en %s.', $upTo, $directory));
            }

            $applied = $this->gateway->applied();
            $toMark = [];
            foreach ($files as $file) {
                if (!isset($applied[$file->name])) {
                    $toMark[] = $file;
                }
                if ($file->name === $upTo) {
                    break;
                }
            }

            if (!$force) {
                $missing = $this->missingEffects($toMark);
                if ($missing !== []) {
                    throw new MigrationFailedException(
                        'La base no tiene todo lo que esas migraciones crean, así que no se marcan como aplicadas. Falta: '
                        . implode(', ', $missing)
                        . '. Aplica a mano lo que falte (o corre las migraciones pendientes sin --baseline) y repite; '
                        . 'si de verdad quieres marcarlas igual, agrega --force.'
                    );
                }
            }

            $marked = [];
            foreach ($toMark as $file) {
                $this->gateway->record($file->name, $file->checksum);
                $marked[] = $file->name;
            }

            return $marked;
        });
    }

    /**
     * @param list<MigrationFile> $files
     *
     * @return list<string> Human-readable gaps ("tabla x", "columna x.y").
     */
    private function missingEffects(array $files): array
    {
        $effects = ExpectedEffects::of($files);
        $missing = [];
        foreach ($effects->tables() as $table) {
            if (!$this->gateway->tableExists($table)) {
                $missing[] = 'tabla ' . $table;
            }
        }
        foreach ($effects->columns() as $table => $columns) {
            foreach ($columns as $column) {
                if (!$this->gateway->columnExists($table, $column)) {
                    $missing[] = sprintf('columna %s.%s', $table, $column);
                }
            }
        }

        return $missing;
    }

    /**
     * Runs every pending migration, in order.
     *
     * @param callable(string): void|null $onStep Called with the file name just before it runs.
     *
     * @return list<string> The names that ran.
     */
    public function migrate(string $directory, ?callable $onStep = null): array
    {
        return $this->locked(function () use ($directory, $onStep): array {
            $state = $this->status($directory);

            if ($state['changed'] !== []) {
                throw new MigrationFailedException(
                    'Estas migraciones ya se aplicaron y su contenido cambió después: '
                    . implode(', ', $state['changed'])
                    . '. Un cambio nuevo va en un archivo nuevo, nunca editando uno aplicado.'
                );
            }

            if ($state['applied'] === 0 && $state['pending'] !== []) {
                throw new MigrationFailedException(
                    'Esta base no tiene ninguna migración registrada. Si ya tiene el esquema al día '
                    . '(base existente o instalada desde schema.sql), corre primero con --baseline para marcarlas '
                    . 'sin ejecutarlas; si no, el comando intentaría volver a crear tablas que ya existen.'
                );
            }

            $ran = [];
            foreach ($state['pending'] as $file) {
                if ($onStep !== null) {
                    $onStep($file->name);
                }
                $this->run($file);
                $this->gateway->record($file->name, $file->checksum);
                $ran[] = $file->name;
            }

            return $ran;
        });
    }

    /** @return list<MigrationFile> In application order. */
    public function files(string $directory): array
    {
        if (!is_dir($directory)) {
            throw new MigrationFailedException(sprintf('No existe la carpeta de migraciones: %s', $directory));
        }

        $paths = glob(rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        $names = array_map('basename', $paths);
        // "120-x" runs before "120b-x" and "93-x" before "120-x": natural order.
        usort($names, 'strnatcasecmp');

        $files = [];
        foreach ($names as $name) {
            $content = (string) file_get_contents(rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name);
            // Same checksum whether git checked the file out with CRLF or LF.
            $content = str_replace("\r\n", "\n", $content);
            if (str_starts_with($content, "\xEF\xBB\xBF")) {
                $content = substr($content, 3);
            }
            $files[] = new MigrationFile($name, hash('sha256', $content), $this->splitter->split($content));
        }

        return $files;
    }

    private function run(MigrationFile $file): void
    {
        foreach ($file->statements as $index => $statement) {
            try {
                $this->gateway->execute($statement);
            } catch (\Throwable $e) {
                throw new MigrationFailedException(sprintf(
                    'Falló %s en la sentencia %d de %d: %s. Las anteriores de ese archivo ya quedaron aplicadas '
                    . '(MariaDB no deshace cambios de esquema): termina el archivo a mano y marca la migración con '
                    . '--baseline=%s.',
                    $file->name,
                    $index + 1,
                    count($file->statements),
                    $e->getMessage(),
                    $file->name,
                ), 0, $e);
            }
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function locked(callable $work): mixed
    {
        if (!$this->lock->acquire(self::LOCK, self::LOCK_SECONDS)) {
            throw new MigrationFailedException('Otra migración está corriendo en esta instancia. Espera a que termine.');
        }

        try {
            return $work();
        } finally {
            $this->lock->release(self::LOCK);
        }
    }
}
