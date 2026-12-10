<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Storage;

use Aws\S3\S3Client;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Xplaya\Core\Access\Contract\FileStorageInterface;
use Xplaya\Core\Access\Contract\StorageConfigurationInterface;
use Xplaya\Core\Access\Exception\StorageUnavailableException;

/**
 * Flysystem over the server's disk or an S3 bucket (or anything that speaks
 * S3: MinIO, Cloudflare R2, Spaces), according to what the settings screen
 * says. The adapter is built on first use, so a change in the settings
 * applies to the next request without clearing any cache.
 */
final class ConfiguredFileStorage implements FileStorageInterface
{
    private ?FilesystemOperator $filesystem = null;
    private ?S3Client $client = null;

    public function __construct(
        private readonly StorageConfigurationInterface $config,
        private readonly string $localDirectory,
    ) {
    }

    public function write(string $key, $stream): void
    {
        try {
            $this->filesystem()->writeStream($key, $stream);
        } catch (StorageUnavailableException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new StorageUnavailableException('No se pudo guardar el archivo en el almacenamiento: ' . $e->getMessage(), 0, $e);
        }
    }

    public function read(string $key)
    {
        try {
            return $this->filesystem()->readStream($key);
        } catch (StorageUnavailableException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new StorageUnavailableException('No se pudo leer el archivo del almacenamiento: ' . $e->getMessage(), 0, $e);
        }
    }

    public function delete(string $key): void
    {
        try {
            $this->filesystem()->delete($key);
        } catch (StorageUnavailableException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new StorageUnavailableException('No se pudo borrar el archivo del almacenamiento: ' . $e->getMessage(), 0, $e);
        }
    }

    public function temporaryUrl(string $key, int $seconds, string $downloadName, string $mimeType): ?string
    {
        if ($this->config->storageDriver() !== 's3') {
            return null;
        }

        $s3 = $this->config->s3Settings();
        $this->filesystem();
        try {
            $command = $this->client?->getCommand('GetObject', [
                'Bucket' => $s3['bucket'],
                'Key' => $this->prefixed($key),
                'ResponseContentDisposition' => 'attachment; filename="' . str_replace('"', '', $downloadName) . '"',
                'ResponseContentType' => $mimeType,
            ]);

            return $command === null ? null : (string) $this->client?->createPresignedRequest($command, '+' . $seconds . ' seconds')->getUri();
        } catch (\Throwable $e) {
            throw new StorageUnavailableException('No se pudo preparar la descarga: ' . $e->getMessage(), 0, $e);
        }
    }

    private function prefixed(string $key): string
    {
        $prefix = trim((string) ($this->config->s3Settings()['prefix'] ?? ''), '/');

        return $prefix === '' ? $key : $prefix . '/' . $key;
    }

    private function filesystem(): FilesystemOperator
    {
        if ($this->filesystem !== null) {
            return $this->filesystem;
        }

        if ($this->config->storageDriver() !== 's3') {
            return $this->filesystem = new Filesystem(new LocalFilesystemAdapter($this->localDirectory));
        }

        $s3 = $this->config->s3Settings();
        if (($s3['bucket'] ?? '') === '' || ($s3['accessKey'] ?? '') === '' || ($s3['secret'] ?? '') === '') {
            throw new StorageUnavailableException('El almacenamiento S3 está incompleto: faltan el bucket, la clave de acceso o el secreto en Configuración general.');
        }

        $options = [
            'version' => 'latest',
            'region' => ($s3['region'] ?? '') !== '' ? $s3['region'] : 'us-east-1',
            'credentials' => ['key' => $s3['accessKey'], 'secret' => $s3['secret']],
        ];
        if (($s3['endpoint'] ?? '') !== '') {
            $options['endpoint'] = $s3['endpoint'];
            $options['use_path_style_endpoint'] = true;
        }
        $this->client = new S3Client($options);

        return $this->filesystem = new Filesystem(new AwsS3V3Adapter($this->client, (string) $s3['bucket'], trim((string) ($s3['prefix'] ?? ''), '/')));
    }
}
