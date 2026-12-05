<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\HelpGatewayInterface;
use Xplaya\Core\Access\Contract\HelpYamlCodecInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Help\HelpEntry;
use Xplaya\Core\Access\Help\HelpEntryValidator;
use Xplaya\Core\Access\Help\HelpStep;
use Xplaya\Core\Access\Help\InvalidHelpException;

/**
 * The only way a help entry gets saved by hand. An entry is edited whole, as
 * YAML, and goes through the same validator the seed importer uses. Every
 * manual save adds one to local_version, which is what keeps a later seed
 * update from overwriting it.
 *
 * No Symfony imports.
 */
final class HelpAdministrator
{
    public const MAX_YAML_BYTES = 100000;

    public function __construct(
        private readonly HelpGatewayInterface $help,
        private readonly HelpYamlCodecInterface $yaml,
        private readonly HelpEntryValidator $validator,
        private readonly IdGeneratorInterface $ids,
    ) {
    }

    /** @return list<HelpEntry> Every entry, active or not, by order. */
    public function all(): array
    {
        return $this->help->findAll();
    }

    public function find(string $id): ?HelpEntry
    {
        return $this->help->find($id);
    }

    /**
     * @return string The id of the new entry (origin custom).
     * @throws InvalidHelpException
     */
    public function create(string $yamlText): string
    {
        $content = $this->validated($yamlText, null);
        if ($this->help->findByKey($content->key) !== null) {
            throw new InvalidHelpException([sprintf('Ya existe una ayuda con la clave "%s".', $content->key)]);
        }

        return $this->help->save(new HelpEntry(
            $this->ids->generate(), $content->key, $content->title, $content->summary, $content->roles, $content->entryContexts,
            $content->steps, $content->sortOrder, $content->nextKey, HelpEntry::ORIGIN_CUSTOM, null, 0, true,
        ));
    }

    /** @throws InvalidHelpException */
    public function update(string $id, string $yamlText): void
    {
        $existing = $this->help->find($id) ?? throw new \LogicException('La ayuda no existe.');
        $content = $this->validated($yamlText, $existing->key);

        $this->help->save($existing->withContent($content, $existing->localVersion + 1, $existing->seedVersion, $existing->origin));
    }

    public function setActive(string $id, bool $active): void
    {
        $existing = $this->help->find($id) ?? throw new \LogicException('La ayuda no existe.');
        $this->help->save($existing->withActive($active));
    }

    /** @throws InvalidHelpException When another entry still continues into this one. */
    public function delete(string $id): void
    {
        $existing = $this->help->find($id) ?? throw new \LogicException('La ayuda no existe.');
        $pointing = array_map(
            static fn (HelpEntry $e): string => $e->key,
            array_values(array_filter($this->help->findAll(), static fn (HelpEntry $e): bool => $e->nextKey === $existing->key)),
        );
        if ($pointing !== []) {
            throw new InvalidHelpException([sprintf('No se puede borrar "%s": %s sigue(n) con ella en "next". Cambia eso primero.', $existing->key, implode(', ', $pointing))]);
        }

        $this->help->delete($id);
    }

    /** The entry as YAML, in the same shape the editor and a seed file use. */
    public function export(string $id): string
    {
        $entry = $this->help->find($id) ?? throw new \LogicException('La ayuda no existe.');

        return $this->yaml->dump($this->toArray($entry));
    }

    /** @return array<string, mixed> */
    public function toArray(HelpEntry $entry): array
    {
        $data = ['key' => $entry->key];
        if ($entry->seedVersion !== null) {
            $data['version'] = $entry->seedVersion;
        }
        $data['title'] = $entry->title;
        if ($entry->summary !== '') {
            $data['summary'] = $entry->summary;
        }
        if ($entry->roles !== []) {
            $data['roles'] = $entry->roles;
        }
        if ($entry->entryContexts !== []) {
            $data['contexts'] = $entry->entryContexts;
        }
        $data['sort_order'] = $entry->sortOrder;
        if ($entry->nextKey !== null) {
            $data['next'] = $entry->nextKey;
        }
        $data['steps'] = array_map(static fn (HelpStep $s): array => $s->toArray(), $entry->steps);

        return $data;
    }

    /** A starting point for a new entry in the editor. */
    public function template(): string
    {
        return "key: nombre-de-la-ayuda\ntitle: Título de la ayuda\nsummary: Una línea que dice para qué sirve.\nroles: []\nsort_order: 100\nsteps:\n  - text: \"Entra a **Menú > Pantalla** y presiona **Nuevo**.\"\n";
    }

    /**
     * @param ?string $expectedKey The key the entry must keep (editing), or null (creating).
     * @throws InvalidHelpException
     */
    private function validated(string $yamlText, ?string $expectedKey): HelpEntry
    {
        if (strlen($yamlText) > self::MAX_YAML_BYTES) {
            throw new InvalidHelpException([sprintf('El texto es demasiado grande (máximo %d KB).', intdiv(self::MAX_YAML_BYTES, 1000))]);
        }

        $data = $this->yaml->parse($yamlText);
        $nextKeys = array_map(static fn (HelpEntry $e): string => $e->key, $this->help->findAll());
        $result = $this->validator->validate($data, $nextKeys, false);
        if (!$result->isValid() || $result->content === null) {
            throw new InvalidHelpException($result->issues);
        }
        if ($expectedKey !== null && $result->content->key !== $expectedKey) {
            throw new InvalidHelpException([sprintf('La clave de una ayuda no se puede cambiar (es "%s").', $expectedKey)]);
        }

        return $result->content;
    }
}
