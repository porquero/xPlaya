<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\Help;

use Xplaya\Core\Access\Contract\HelpGatewayInterface;
use Xplaya\Core\Access\Contract\HelpYamlCodecInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\TransactionRunnerInterface;
use Xplaya\Core\Access\Help\HelpEntry;
use Xplaya\Core\Access\Help\HelpEntryValidator;
use Xplaya\Core\Access\Help\InvalidHelpException;

/**
 * Loads a seed file of help entries that a vertical ships. The whole file is
 * checked first and nothing is written unless every entry is sound; then it
 * is applied in one transaction. Running it twice leaves the same result.
 *
 * What happens to each entry depends on what the base already holds under its
 * key, and never throws away a person's work unless asked by name:
 *
 *   - not there                                  -> created (origin seed)
 *   - seed, never edited, newer version          -> updated
 *   - seed, edited here, newer version           -> kept, update announced
 *   - same (or older) version                    -> unchanged
 *   - created by hand with that key              -> kept, conflict announced
 *   - asked for by name with overwrite           -> replaced, edits gone
 *
 * Entries that are in the base and not in the file are reported and kept.
 * No Symfony imports.
 */
final class HelpImporter
{
    public const MAX_FILE_BYTES = 500000;

    public const MAX_ENTRIES = 500;

    public function __construct(
        private readonly HelpGatewayInterface $help,
        private readonly HelpYamlCodecInterface $yaml,
        private readonly HelpEntryValidator $validator,
        private readonly IdGeneratorInterface $ids,
        private readonly TransactionRunnerInterface $transactions,
    ) {
    }

    /**
     * @param list<string> $overwrite Keys to replace even if edited here.
     * @throws InvalidHelpException With every problem of the file; nothing was written.
     */
    public function import(string $yamlText, bool $dryRun = false, array $overwrite = []): HelpImportReport
    {
        if (strlen($yamlText) > self::MAX_FILE_BYTES) {
            throw new InvalidHelpException([sprintf('El archivo es demasiado grande (máximo %d KB).', intdiv(self::MAX_FILE_BYTES, 1000))]);
        }

        $data = $this->yaml->parse($yamlText);
        if (!is_array($data) || $data === [] || !array_is_list($data)) {
            throw new InvalidHelpException(['El archivo debe ser una lista de ayudas (cada una empieza con "- key: ...").']);
        }
        if (count($data) > self::MAX_ENTRIES) {
            throw new InvalidHelpException([sprintf('El archivo trae más de %d ayudas.', self::MAX_ENTRIES)]);
        }

        $fileKeys = [];
        foreach ($data as $raw) {
            if (is_array($raw) && is_string($raw['key'] ?? null)) {
                $fileKeys[] = $raw['key'];
            }
        }
        $dbKeys = array_map(static fn (HelpEntry $e): string => $e->key, $this->help->findAll());
        $nextKeys = array_values(array_unique([...$fileKeys, ...$dbKeys]));

        $issues = [];
        foreach (array_count_values($fileKeys) as $key => $times) {
            if ($times > 1) {
                $issues[] = sprintf('La clave "%s" aparece más de una vez en el archivo.', (string) $key);
            }
        }
        $drafts = [];
        foreach ($data as $raw) {
            $result = $this->validator->validate($raw, $nextKeys, true);
            if (!$result->isValid()) {
                array_push($issues, ...$result->issues);
                continue;
            }
            $drafts[] = $result;
        }
        foreach ($overwrite as $key) {
            if (!in_array($key, $fileKeys, true)) {
                $issues[] = sprintf('--overwrite pide "%s", que no está en el archivo.', $key);
            }
        }
        if ($issues !== []) {
            throw new InvalidHelpException($issues);
        }

        $report = new HelpImportReport($dryRun);
        $plan = [];
        foreach ($drafts as $draft) {
            $content = $draft->content;
            \assert($content !== null && $draft->version !== null);
            $plan[] = [$content, $draft->version, $this->decide($content, $draft->version, in_array($content->key, $overwrite, true), $report)];
        }

        $inFile = $fileKeys;
        $report->setNotInFile(array_map(
            static fn (HelpEntry $e): string => sprintf('%s (%s)', $e->key, $e->origin),
            array_values(array_filter($this->help->findAll(), static fn (HelpEntry $e): bool => !in_array($e->key, $inFile, true))),
        ));

        if (!$dryRun) {
            $this->transactions->transactional(function () use ($plan): void {
                foreach ($plan as [$content, $version, $action]) {
                    if ($action === HelpImportReport::CREATED || $action === HelpImportReport::UPDATED) {
                        $existing = $this->help->findByKey($content->key);
                        $this->help->save(new HelpEntry(
                            $existing?->id ?? $this->ids->generate(),
                            $content->key, $content->title, $content->summary, $content->roles, $content->entryContexts,
                            $content->steps, $content->sortOrder, $content->nextKey, HelpEntry::ORIGIN_SEED, $version, 0,
                            $existing?->isActive ?? true,
                        ));
                    }
                }
            });
        }

        return $report;
    }

    /** Decides what to do with one entry and writes the line of the report; returns CREATED/UPDATED when it must be written. */
    private function decide(HelpEntry $incoming, int $version, bool $overwrite, HelpImportReport $report): string
    {
        $existing = $this->help->findByKey($incoming->key);

        if ($existing === null) {
            $report->add($incoming->key, HelpImportReport::CREATED, sprintf('creada (versión %d).', $version));

            return HelpImportReport::CREATED;
        }
        if ($overwrite) {
            $report->add($incoming->key, HelpImportReport::UPDATED, 'reemplazada por el archivo; se descartaron las ediciones locales.');

            return HelpImportReport::UPDATED;
        }
        if ($existing->origin === HelpEntry::ORIGIN_CUSTOM) {
            $report->add($incoming->key, HelpImportReport::KEPT, 'conflicto de clave: ya existe una ayuda creada a mano con esa clave; se conservó.');

            return HelpImportReport::KEPT;
        }

        $current = $existing->seedVersion ?? 0;
        if ($version <= $current) {
            $report->add($incoming->key, HelpImportReport::UNCHANGED, sprintf('sin cambios (versión %d).', $current));

            return HelpImportReport::UNCHANGED;
        }
        if ($existing->localVersion > 0) {
            $report->add($incoming->key, HelpImportReport::KEPT, sprintf('se conservó la edición local; actualización disponible (version %d > seed_version %d).', $version, $current));

            return HelpImportReport::KEPT;
        }

        $report->add($incoming->key, HelpImportReport::UPDATED, sprintf('actualizada de la versión %d a la %d.', $current, $version));

        return HelpImportReport::UPDATED;
    }
}
