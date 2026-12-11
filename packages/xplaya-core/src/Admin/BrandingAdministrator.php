<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\FileStorageInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\SystemSettingGatewayInterface;
use Xplaya\Core\Access\Exception\StorageUnavailableException;

/**
 * The images that brand the application: the logo for light backgrounds, the
 * logo for dark backgrounds (the sidebar is always dark) and the favicon.
 * Each one is either the default shipped with the system or a file the
 * administrator uploaded to the configured storage.
 */
final class BrandingAdministrator
{
    /** Public name of each image => key in the settings row. */
    public const KINDS = ['logo' => 'logoLight', 'logo-oscuro' => 'logoDark', 'favicon' => 'favicon'];

    public const MAX_BYTES = 1048576;

    private const DEFAULT_FILES = ['logo' => 'logo-claro.svg', 'logo-oscuro' => 'logo-oscuro.svg', 'favicon' => 'favicon.svg'];

    private const MIME_BY_EXTENSION = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
    ];

    /** @var array{logoLight: ?string, logoDark: ?string, favicon: ?string}|null */
    private ?array $stored = null;

    public function __construct(
        private readonly SystemSettingGatewayInterface $settings,
        private readonly FileStorageInterface $storage,
        private readonly IdGeneratorInterface $ids,
        private readonly string $defaultsDirectory,
    ) {
    }

    public function isCustom(string $kind): bool
    {
        return $this->storedKey($kind) !== null;
    }

    /** Short token that changes with every upload, to bypass the browser cache. */
    public function version(string $kind): string
    {
        $key = $this->storedKey($kind);

        return $key === null ? 'd' : substr(md5($key), 0, 8);
    }

    /**
     * @return array{stream: resource, mime: string}
     */
    public function read(string $kind): array
    {
        $key = $this->storedKey($kind);
        if ($key !== null) {
            try {
                return ['stream' => $this->storage->read($key), 'mime' => $this->mimeFor($key)];
            } catch (StorageUnavailableException) {
                // Falls back to the default image rather than a broken logo.
            }
        }

        $path = rtrim($this->defaultsDirectory, '/\\') . DIRECTORY_SEPARATOR . self::DEFAULT_FILES[$this->assertKind($kind)];
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('No se encontró la imagen por defecto.');
        }

        return ['stream' => $stream, 'mime' => 'image/svg+xml'];
    }

    /** @throws \InvalidArgumentException when the file is not an acceptable image */
    public function upload(string $kind, string $originalName, string $tmpPath): void
    {
        $this->assertKind($kind);

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!isset(self::MIME_BY_EXTENSION[$extension])) {
            throw new \InvalidArgumentException('La imagen debe ser PNG, JPG, GIF, WEBP, SVG o ICO.');
        }
        if ($extension === 'ico' && $kind !== 'favicon') {
            throw new \InvalidArgumentException('El formato ICO solo sirve para el favicon.');
        }

        $size = @filesize($tmpPath);
        if ($size === false || $size === 0) {
            throw new \InvalidArgumentException('El archivo está vacío.');
        }
        if ($size > self::MAX_BYTES) {
            throw new \InvalidArgumentException('La imagen supera el máximo de 1 MB.');
        }

        if ($extension === 'svg') {
            $this->assertSafeSvg((string) file_get_contents($tmpPath));
        } elseif (@getimagesize($tmpPath) === false) {
            throw new \InvalidArgumentException('El archivo no es una imagen válida.');
        }

        $key = 'branding/' . $kind . '-' . $this->ids->generate() . '.' . $extension;
        $stream = fopen($tmpPath, 'rb');
        if ($stream === false) {
            throw new \InvalidArgumentException('No se pudo leer el archivo.');
        }
        try {
            $this->storage->write($key, $stream);
        } finally {
            fclose($stream);
        }

        $this->replaceKey($kind, $key);
    }

    /** Goes back to the default image. */
    public function reset(string $kind): void
    {
        $this->assertKind($kind);
        $this->replaceKey($kind, null);
    }

    private function replaceKey(string $kind, ?string $newKey): void
    {
        $stored = $this->settings->findBranding();
        $field = self::KINDS[$kind];
        $old = $stored[$field];
        $stored[$field] = $newKey;
        $this->settings->saveBranding($stored);
        $this->stored = $stored;

        if ($old !== null) {
            try {
                $this->storage->delete($old);
            } catch (StorageUnavailableException) {
                // An orphan image is harmless; the new one is already in use.
            }
        }
    }

    private function storedKey(string $kind): ?string
    {
        if (!isset(self::KINDS[$kind])) {
            return null;
        }
        $this->stored ??= $this->settings->findBranding();

        return $this->stored[self::KINDS[$kind]];
    }

    private function mimeFor(string $key): string
    {
        return self::MIME_BY_EXTENSION[strtolower(pathinfo($key, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    private function assertKind(string $kind): string
    {
        if (!isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException('Imagen desconocida.');
        }

        return $kind;
    }

    /** An SVG can carry scripts; only a plain drawing is accepted. */
    private function assertSafeSvg(string $svg): void
    {
        if (stripos($svg, '<svg') === false) {
            throw new \InvalidArgumentException('El archivo no es un SVG válido.');
        }
        if (preg_match('/<\s*(script|foreignObject|iframe|embed|object)\b|\bon[a-z]+\s*=|javascript:|<!ENTITY|\bhref\s*=\s*["\']\s*(?!#)/i', $svg) === 1) {
            throw new \InvalidArgumentException('El SVG contiene elementos no permitidos (scripts o enlaces externos).');
        }
    }
}
