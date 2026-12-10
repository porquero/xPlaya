<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/** Where and how files are stored, as saved in the settings screen. */
interface StorageConfigurationInterface
{
    /** 'local' (default) or 's3'. */
    public function storageDriver(): string;

    /** @return array{bucket: ?string, region: ?string, endpoint: ?string, accessKey: ?string, secret: ?string, prefix: ?string} secret in plain text, only for making requests */
    public function s3Settings(): array;

    public function maxFileMegabytes(): int;

    /** @return array<int, string> lowercase extensions without the dot */
    public function allowedExtensions(): array;
}
