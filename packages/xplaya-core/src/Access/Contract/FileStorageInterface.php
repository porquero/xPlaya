<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Where the bytes of uploaded files live: the server's disk or an S3 bucket,
 * chosen in the settings screen. Only keys cross this boundary, never paths.
 */
interface FileStorageInterface
{
    /** @param resource $stream */
    public function write(string $key, $stream): void;

    /** @return resource */
    public function read(string $key);

    public function delete(string $key): void;

    /**
     * A short-lived address the browser can download from directly, or null
     * when the storage cannot give one (the server's own disk): the caller
     * then streams the file itself.
     */
    public function temporaryUrl(string $key, int $seconds, string $downloadName, string $mimeType): ?string;
}
