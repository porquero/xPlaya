<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\FileGatewayInterface;
use Xplaya\Core\Access\Contract\FileStorageInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\StorageConfigurationInterface;
use Xplaya\Core\Access\Exception\FieldNotAllowedException;
use Xplaya\Core\Access\Exception\InvalidFileException;
use Xplaya\Core\Access\Meta\FieldType;

/**
 * Receives a file for a file field: checks that the person may write that
 * field, that the file is of an allowed type and not too big, keeps its bytes
 * in the configured storage and leaves it waiting to be attached when the
 * record is saved. Everything about the record itself still goes through
 * DataAccess.
 */
final class FileUploads
{
    /** Allowed when the settings screen leaves the list empty. */
    public const DEFAULT_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'zip'];

    /** Never accepted, whatever the settings say: they can run or script. */
    public const BLOCKED_EXTENSIONS = ['php', 'phtml', 'phar', 'exe', 'dll', 'bat', 'cmd', 'com', 'sh', 'js', 'mjs', 'html', 'htm', 'svg', 'xhtml', 'jar', 'msi', 'vbs', 'ps1'];

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly FileGatewayInterface $files,
        private readonly FileStorageInterface $storage,
        private readonly StorageConfigurationInterface $config,
        private readonly IdGeneratorInterface $ids,
    ) {
    }

    /**
     * @param string|null $recordId null while the record does not exist yet (the create form)
     * @return string the id to put in the field
     */
    public function upload(string $entityType, ?string $recordId, string $field, string $originalName, string $tmpPath, UserContext $actor): string
    {
        $meta = $this->entities->get($entityType);
        $definition = $meta->fieldByLogicalName($field);
        if ($definition === null || !in_array($definition->type, [FieldType::File, FieldType::Files], true)) {
            throw new FieldNotAllowedException($entityType, $field);
        }

        $writable = $recordId === null
            ? $this->dataAccess->creatableFieldNames($entityType, $actor)
            : $this->dataAccess->editableFieldNames($entityType, $recordId, $actor);
        if (!in_array($field, $writable, true)) {
            throw new FieldNotAllowedException($entityType, $field);
        }

        $name = self::cleanName($originalName);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $allowed = $this->config->allowedExtensions() !== [] ? $this->config->allowedExtensions() : self::DEFAULT_EXTENSIONS;
        if ($extension === '' || in_array($extension, self::BLOCKED_EXTENSIONS, true) || !in_array($extension, $allowed, true)) {
            throw new InvalidFileException($field, sprintf('el tipo de archivo no está permitido. Permitidos: %s.', implode(', ', array_diff($allowed, self::BLOCKED_EXTENSIONS))));
        }

        $size = @filesize($tmpPath);
        if ($size === false || $size === 0) {
            throw new InvalidFileException($field, 'el archivo está vacío.');
        }
        $maxBytes = $this->config->maxFileMegabytes() * 1024 * 1024;
        if ($size > $maxBytes) {
            throw new InvalidFileException($field, sprintf('el archivo supera el máximo de %d MB.', $this->config->maxFileMegabytes()));
        }

        $mime = self::detectMime($tmpPath);
        if (str_contains($mime, 'html') || str_contains($mime, 'php') || str_contains($mime, 'javascript') || str_contains($mime, 'x-sh')) {
            throw new InvalidFileException($field, 'el contenido del archivo no está permitido.');
        }

        $id = $this->ids->generate();
        $key = 'files/' . date('Y/m') . '/' . $id;
        $stream = fopen($tmpPath, 'rb');
        if ($stream === false) {
            throw new InvalidFileException($field, 'no se pudo leer el archivo.');
        }
        try {
            $this->storage->write($key, $stream);
        } finally {
            fclose($stream);
        }
        $this->files->insertPending($id, $entityType, $field, $name, $mime, (int) $size, $key, $actor->userId);

        return $id;
    }

    /** A name safe to show and to send back: no path, no control characters, bounded. */
    private static function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F"<>|:*?]+/u', '', $name) ?? '';
        $name = trim($name);

        return mb_substr($name === '' ? 'archivo' : $name, 0, 200);
    }

    private static function detectMime(string $path): string
    {
        $mime = function_exists('mime_content_type') ? @mime_content_type($path) : false;

        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }
}
