<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Xplaya\Core\Access\Contract\FileGatewayInterface;
use Xplaya\Core\Access\Meta\FileList;

/** `file_info(id)` - name and size of an uploaded file, for showing it next to its field. */
final class FileExtension extends AbstractExtension
{
    /** @var array<string, array{originalName: string, size: int}|null> */
    private array $known = [];

    public function __construct(private readonly FileGatewayInterface $files)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('file_info', $this->info(...)),
            new TwigFunction('file_list', $this->listOf(...)),
        ];
    }

    /**
     * The files of a single or multiple file value, leaving out any that no
     * longer exist.
     *
     * @return list<array{id: string, originalName: string, size: int, sizeText: string}>
     */
    public function listOf(mixed $value): array
    {
        $files = [];
        foreach (FileList::parse($value) as $id) {
            $info = $this->info($id);
            if ($info !== null) {
                $files[] = ['id' => $id] + $info;
            }
        }

        return $files;
    }

    /** @return array{originalName: string, size: int, sizeText: string}|null */
    public function info(mixed $id): ?array
    {
        if (!is_string($id) || $id === '') {
            return null;
        }
        if (!array_key_exists($id, $this->known)) {
            $this->known[$id] = $this->files->findNames([$id])[$id] ?? null;
        }
        $info = $this->known[$id];
        if ($info === null) {
            return null;
        }
        $kb = $info['size'] / 1024;

        return $info + ['sizeText' => $kb < 1024 ? sprintf('%d KB', max(1, (int) round($kb))) : sprintf('%.1f MB', $kb / 1024)];
    }
}
