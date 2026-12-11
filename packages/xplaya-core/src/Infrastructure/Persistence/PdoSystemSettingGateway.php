<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\SystemSettingGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO sobre xplaya_system_setting, misma razon que
 * PdoLayoutGateway/PdoLabelGateway: tabla chica, de forma fija, sin
 * necesidad de Doctrine DBAL. A diferencia de esas dos, esta tabla tiene
 * una UNICA fila (id fijo en 1) en vez de una por entidad - saveBaseCurrencyId()
 * hace upsert siempre contra ese mismo id, nunca inserta una fila
 * distinta.
 */
final class PdoSystemSettingGateway implements SystemSettingGatewayInterface
{
    private const SINGLETON_ID = 1;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findBaseCurrencyId(): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT base_currency_id
             FROM {$this->naming->physical('system_setting')}
             WHERE id = :id"
        );
        $stmt->execute(['id' => self::SINGLETON_ID]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function saveBaseCurrencyId(?string $currencyId): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('system_setting')}
                (id, base_currency_id, created_at, modified_at)
             VALUES (:id, :baseCurrencyId, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                base_currency_id = VALUES(base_currency_id),
                modified_at = NOW()"
        );
        $stmt->execute([
            'id' => self::SINGLETON_ID,
            'baseCurrencyId' => $currencyId,
        ]);
    }

    /** B045: mismo patron singleton que findBaseCurrencyId(). */
    public function findDateFormat(): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT date_format
             FROM {$this->naming->physical('system_setting')}
             WHERE id = :id"
        );
        $stmt->execute(['id' => self::SINGLETON_ID]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** B045: mismo upsert que saveBaseCurrencyId(), columna distinta. */
    public function saveDateFormat(?string $format): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('system_setting')}
                (id, date_format, created_at, modified_at)
             VALUES (:id, :dateFormat, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                date_format = VALUES(date_format),
                modified_at = NOW()"
        );
        $stmt->execute([
            'id' => self::SINGLETON_ID,
            'dateFormat' => $format,
        ]);
    }

    /** B045: mismo patron singleton que findBaseCurrencyId(). */
    public function findTimeFormat(): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT time_format
             FROM {$this->naming->physical('system_setting')}
             WHERE id = :id"
        );
        $stmt->execute(['id' => self::SINGLETON_ID]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** B045: mismo upsert que saveBaseCurrencyId(), columna distinta. */
    public function saveTimeFormat(?string $format): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('system_setting')}
                (id, time_format, created_at, modified_at)
             VALUES (:id, :timeFormat, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                time_format = VALUES(time_format),
                modified_at = NOW()"
        );
        $stmt->execute([
            'id' => self::SINGLETON_ID,
            'timeFormat' => $format,
        ]);
    }

    public function findTimeZone(): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT time_zone
             FROM {$this->naming->physical('system_setting')}
             WHERE id = :id"
        );
        $stmt->execute(['id' => self::SINGLETON_ID]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function findSchedulerLastTick(): ?string
    {
        $stmt = $this->pdo->prepare("SELECT scheduler_last_tick FROM {$this->naming->physical('system_setting')} WHERE id = :id");
        $stmt->execute(['id' => self::SINGLETON_ID]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function saveSchedulerLastTick(string $utcMoment): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('system_setting')} (id, scheduler_last_tick, created_at, modified_at)
             VALUES (:id, :tick, NOW(), NOW())
             ON DUPLICATE KEY UPDATE scheduler_last_tick = VALUES(scheduler_last_tick)"
        );
        $stmt->execute(['id' => self::SINGLETON_ID, 'tick' => $utcMoment]);
    }

    public function findStorageSettings(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT storage_driver, storage_bucket, storage_region, storage_endpoint, storage_access_key, storage_secret, storage_prefix, file_max_mb, file_extensions
             FROM {$this->naming->physical('system_setting')}
             WHERE id = :id"
        );
        $stmt->execute(['id' => self::SINGLETON_ID]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $text = static fn (string $key): ?string => isset($row[$key]) && $row[$key] !== '' ? (string) $row[$key] : null;

        return [
            'driver' => $text('storage_driver'),
            'bucket' => $text('storage_bucket'),
            'region' => $text('storage_region'),
            'endpoint' => $text('storage_endpoint'),
            'accessKey' => $text('storage_access_key'),
            'secret' => $text('storage_secret'),
            'prefix' => $text('storage_prefix'),
            'maxMb' => isset($row['file_max_mb']) && $row['file_max_mb'] !== null ? (int) $row['file_max_mb'] : null,
            'extensions' => $text('file_extensions'),
        ];
    }

    public function saveStorageSettings(array $settings): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('system_setting')}
                (id, storage_driver, storage_bucket, storage_region, storage_endpoint, storage_access_key, storage_secret, storage_prefix, file_max_mb, file_extensions, created_at, modified_at)
             VALUES (:id, :driver, :bucket, :region, :endpoint, :accessKey, :secret, :prefix, :maxMb, :extensions, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                storage_driver = VALUES(storage_driver),
                storage_bucket = VALUES(storage_bucket),
                storage_region = VALUES(storage_region),
                storage_endpoint = VALUES(storage_endpoint),
                storage_access_key = VALUES(storage_access_key),
                storage_secret = VALUES(storage_secret),
                storage_prefix = VALUES(storage_prefix),
                file_max_mb = VALUES(file_max_mb),
                file_extensions = VALUES(file_extensions),
                modified_at = NOW()"
        );
        $stmt->execute([
            'id' => self::SINGLETON_ID,
            'driver' => $settings['driver'],
            'bucket' => $settings['bucket'],
            'region' => $settings['region'],
            'endpoint' => $settings['endpoint'],
            'accessKey' => $settings['accessKey'],
            'secret' => $settings['secret'],
            'prefix' => $settings['prefix'],
            'maxMb' => $settings['maxMb'],
            'extensions' => $settings['extensions'],
        ]);
    }

    public function findAiProvider(): ?string
    {
        return $this->findColumn('ai_provider');
    }

    public function findAiModel(): ?string
    {
        return $this->findColumn('ai_model');
    }

    public function findAiApiKey(): ?string
    {
        return $this->findColumn('ai_api_key');
    }

    public function saveAiSettings(?string $provider, ?string $model, ?string $encryptedApiKey): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('system_setting')}
                (id, ai_provider, ai_model, ai_api_key, created_at, modified_at)
             VALUES (:id, :provider, :model, :apiKey, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                ai_provider = VALUES(ai_provider),
                ai_model = VALUES(ai_model),
                ai_api_key = VALUES(ai_api_key),
                modified_at = NOW()"
        );
        $stmt->execute([
            'id' => self::SINGLETON_ID,
            'provider' => $provider,
            'model' => $model,
            'apiKey' => $encryptedApiKey,
        ]);
    }

    private function findColumn(string $column): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT {$column}
             FROM {$this->naming->physical('system_setting')}
             WHERE id = :id"
        );
        $stmt->execute(['id' => self::SINGLETON_ID]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function saveTimeZone(?string $timeZone): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('system_setting')}
                (id, time_zone, created_at, modified_at)
             VALUES (:id, :timeZone, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                time_zone = VALUES(time_zone),
                modified_at = NOW()"
        );
        $stmt->execute([
            'id' => self::SINGLETON_ID,
            'timeZone' => $timeZone,
        ]);
    }

    public function findBranding(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT logo_light_key, logo_dark_key, favicon_key
             FROM {$this->naming->physical('system_setting')}
             WHERE id = :id"
        );
        $stmt->execute(['id' => self::SINGLETON_ID]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $clean = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;

        return [
            'logoLight' => $clean($row['logo_light_key'] ?? null),
            'logoDark' => $clean($row['logo_dark_key'] ?? null),
            'favicon' => $clean($row['favicon_key'] ?? null),
        ];
    }

    public function saveBranding(array $branding): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('system_setting')}
                (id, logo_light_key, logo_dark_key, favicon_key, created_at, modified_at)
             VALUES (:id, :light, :dark, :favicon, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                logo_light_key = VALUES(logo_light_key),
                logo_dark_key = VALUES(logo_dark_key),
                favicon_key = VALUES(favicon_key),
                modified_at = NOW()"
        );
        $stmt->execute([
            'id' => self::SINGLETON_ID,
            'light' => $branding['logoLight'],
            'dark' => $branding['logoDark'],
            'favicon' => $branding['favicon'],
        ]);
    }
}
