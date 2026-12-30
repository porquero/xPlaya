<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Trial\TrialMode;
use Xplaya\Core\Access\Contract\AiConfigurationInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;
use Xplaya\Core\Access\Contract\StorageConfigurationInterface;
use Xplaya\Core\Access\Contract\TimeZoneProviderInterface;
use Xplaya\Core\Access\Contract\SystemSettingGatewayInterface;
use Xplaya\Core\Access\Meta\DateDisplayFormat;
use Xplaya\Core\Access\Meta\TimeDisplayFormat;

/**
 * La logica de negocio detras de "/admin/settings" (B036): hoy solo la
 * moneda base, mas adelante idioma/decimales/formato de moneda/zona
 * horaria/separadores/formato de fecha - todo lo que Cristian ya
 * mencionó para ir sumando incrementalmente. Mismo molde que
 * PermissionAdministrator/MenuAdministrator/SchemaSynchronizer: cero
 * imports de Symfony (regla 13), solo SystemSettingGatewayInterface.
 *
 * A diferencia de MenuAdministrator::setVisible()/reorder() (que
 * deliberadamente NO pasan por ningun Administrator porque son "gateway
 * puro, sin ninguna validacion de negocio que mover"), esta clase SI
 * existe desde el primer valor global (moneda base), aunque
 * setBaseCurrencyId() hoy no tenga mas validacion que "cadena vacia
 * cuenta como null" - la razon es que este modulo va a CRECER (cada
 * valor global nuevo puede llegar con su propia validacion: un formato de
 * fecha invalido, una zona horaria desconocida, etc.) y ya tener el
 * facade evita que el dia de manana una validacion nueva quede repartida
 * entre el controlador y el gateway. Ver tambien el docblock de
 * SystemSettingGatewayInterface sobre por que cada valor global es un
 * metodo find/save propio, nunca un getSetting(key)/setSetting(key,
 * value) generico.
 *
 * Deliberadamente SIN validar que $currencyId corresponda a una fila real
 * de Moneda (regla 8: sin CHECK/FK en ningun lado del motor) - igual
 * criterio que Contact.accountId, nunca validado contra Account tampoco.
 * La pantalla que llama a esto solo ofrece ids reales en su <select>, asi
 * que en la practica esto nunca pasa; una referencia colgada por un
 * borrado externo directo a la base queda, a proposito, como caso
 * limite no manejado, igual que en el resto del motor.
 */
final class SystemSettingsAdministrator implements AiConfigurationInterface, StorageConfigurationInterface, TimeZoneProviderInterface
{
    public const DEFAULT_MAX_FILE_MB = 10;
    public const MAX_FILE_MB_LIMIT = 100;

    /** Suggested model per provider, only a hint in the screen. */
    public const AI_SUGGESTED_MODELS = ['claude' => 'claude-sonnet-5-5', 'openrouter' => 'anthropic/claude-sonnet-4.6'];
    public const AI_PROVIDERS = ['claude' => 'Claude (Anthropic)', 'openrouter' => 'OpenRouter'];

    public function __construct(
        private readonly SystemSettingGatewayInterface $settings,
        private readonly SecretCipherInterface $cipher,
        private readonly ?TrialMode $trial = null,
    ) {
    }

    public function provider(): ?string
    {
        $value = $this->settings->findAiProvider();

        return $value !== null && isset(self::AI_PROVIDERS[$value]) ? $value : null;
    }

    public function model(): ?string
    {
        return $this->settings->findAiModel();
    }

    public function apiKey(): ?string
    {
        $stored = $this->settings->findAiApiKey();

        return $stored === null ? null : $this->cipher->decrypt($stored);
    }

    public function storageDriver(): string
    {
        return $this->settings->findStorageSettings()['driver'] === 's3' ? 's3' : 'local';
    }

    public function s3Settings(): array
    {
        $stored = $this->settings->findStorageSettings();

        return [
            'bucket' => $stored['bucket'],
            'region' => $stored['region'],
            'endpoint' => $stored['endpoint'],
            'accessKey' => $stored['accessKey'],
            'secret' => $stored['secret'] === null ? null : $this->cipher->decrypt($stored['secret']),
            'prefix' => $stored['prefix'],
        ];
    }

    public function maxFileMegabytes(): int
    {
        $value = $this->settings->findStorageSettings()['maxMb'];

        return $value !== null && $value >= 1 && $value <= self::MAX_FILE_MB_LIMIT ? $value : self::DEFAULT_MAX_FILE_MB;
    }

    public function allowedExtensions(): array
    {
        return self::parseExtensions((string) $this->settings->findStorageSettings()['extensions']);
    }

    /** What the screen shows back: everything but the secret. */
    public function storageForm(): array
    {
        $stored = $this->settings->findStorageSettings();

        return [
            'driver' => $this->storageDriver(),
            'bucket' => $stored['bucket'],
            'region' => $stored['region'],
            'endpoint' => $stored['endpoint'],
            'accessKey' => $stored['accessKey'],
            'hasSecret' => $stored['secret'] !== null,
            'prefix' => $stored['prefix'],
            'maxMb' => $this->maxFileMegabytes(),
            'extensions' => implode(', ', $this->allowedExtensions()),
        ];
    }

    /** A blank secret keeps the one already saved; $clearSecret removes it. */
    public function setStorageSettings(string $driver, ?string $bucket, ?string $region, ?string $endpoint, ?string $accessKey, ?string $secret, ?string $prefix, ?string $maxMb, ?string $extensions, bool $clearSecret = false): void
    {
        $driver = trim($driver);
        if ($driver !== '' && !in_array($driver, ['local', 's3'], true)) {
            throw new \InvalidArgumentException(sprintf('Almacenamiento desconocido: "%s".', $driver));
        }
        $clean = static fn (?string $v): ?string => $v === null || trim($v) === '' ? null : trim($v);
        $endpoint = $clean($endpoint);
        if ($endpoint !== null && preg_match('#^https?://[^\s]+$#i', $endpoint) !== 1) {
            throw new \InvalidArgumentException('El endpoint debe empezar con http:// o https://.');
        }
        if ($this->trial?->isEnabled() && ($driver === 's3' || $endpoint !== null)) {
            throw new \InvalidArgumentException('En la prueba gratuita los archivos se guardan en el servidor.');
        }
        $prefix = $clean($prefix);
        if ($prefix !== null && preg_match('#^[A-Za-z0-9._/-]+$#', $prefix) !== 1) {
            throw new \InvalidArgumentException('La carpeta (prefijo) solo admite letras, números, punto, guion y barra.');
        }
        $mb = $clean($maxMb);
        if ($mb !== null && (!ctype_digit($mb) || (int) $mb < 1 || (int) $mb > self::MAX_FILE_MB_LIMIT)) {
            throw new \InvalidArgumentException(sprintf('El tamaño máximo debe estar entre 1 y %d MB.', self::MAX_FILE_MB_LIMIT));
        }
        $extensions = self::parseExtensions((string) $extensions);

        $stored = $this->settings->findStorageSettings();
        $secret = $secret === null ? '' : trim($secret);
        $secretStored = $clearSecret ? null : ($secret !== '' ? $this->cipher->encrypt($secret) : $stored['secret']);

        $this->settings->saveStorageSettings([
            'driver' => $driver === '' ? null : $driver,
            'bucket' => $clean($bucket),
            'region' => $clean($region),
            'endpoint' => $endpoint,
            'accessKey' => $clean($accessKey),
            'secret' => $secretStored,
            'prefix' => $prefix,
            'maxMb' => $mb === null ? null : (int) $mb,
            'extensions' => $extensions === [] ? null : implode(',', $extensions),
        ]);
    }

    /** @return array<int, string> */
    private static function parseExtensions(string $text): array
    {
        $parts = preg_split('/[\s,;]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $parts = array_map(static fn (string $p): string => ltrim($p, '.'), $parts);

        return array_values(array_unique(array_filter($parts, static fn (string $p): bool => preg_match('/^[a-z0-9]{1,10}$/', $p) === 1)));
    }

    public function hasAiApiKey(): bool
    {
        return $this->settings->findAiApiKey() !== null;
    }

    /**
     * Saves provider, model and key. A blank key keeps the one already saved
     * (the screen never shows it back); $clearKey removes it.
     */
    public function setAiSettings(?string $provider, ?string $model, ?string $apiKey, bool $clearKey = false): void
    {
        $provider = $provider === null ? '' : trim($provider);
        $model = $model === null ? '' : trim($model);
        $apiKey = $apiKey === null ? '' : trim($apiKey);

        if ($provider !== '' && !isset(self::AI_PROVIDERS[$provider])) {
            throw new \InvalidArgumentException(sprintf('Proveedor de IA desconocido: "%s".', $provider));
        }
        if (mb_strlen($model) > 100) {
            throw new \InvalidArgumentException('El modelo no puede superar 100 caracteres.');
        }
        if (preg_match('/\s/', $apiKey) === 1) {
            throw new \InvalidArgumentException('La clave no puede contener espacios.');
        }
        if (mb_strlen($apiKey) > 500) {
            throw new \InvalidArgumentException('La clave es demasiado larga.');
        }

        if ($clearKey) {
            $stored = null;
        } elseif ($apiKey !== '') {
            $stored = $this->cipher->encrypt($apiKey);
        } else {
            $stored = $this->settings->findAiApiKey();
        }

        $this->settings->saveAiSettings($provider === '' ? null : $provider, $model === '' ? null : $model, $stored);
    }

    /** Null si nunca se configuro ninguna moneda base. */
    public function getBaseCurrencyId(): ?string
    {
        return $this->settings->findBaseCurrencyId();
    }

    /** Cadena vacia se trata igual que null: "sin moneda base configurada". */
    public function setBaseCurrencyId(?string $currencyId): void
    {
        $currencyId = $currencyId !== null ? trim($currencyId) : null;

        $this->settings->saveBaseCurrencyId($currencyId === '' ? null : $currencyId);
    }

    /**
     * B045: a diferencia de getBaseCurrencyId() (que devuelve null "sin
     * inventar ningun default" - ver el docblock de
     * SystemSettingGatewayInterface::findBaseCurrencyId()), esto SI
     * inventa uno (Ymd/ISO) cuando nunca se configuro nada - una fecha sin
     * ningun formato elegido no es una ambiguedad real como "que moneda
     * uso" (no hay una entidad que consultar), es una pantalla de listado/
     * detalle que necesita mostrar ALGO ya mismo. Nunca revienta ante un
     * valor guardado que ya no exista en el enum (una version vieja de
     * este codigo, un valor tocado a mano en la base) - cae al mismo
     * default.
     */
    public function getDateFormat(): DateDisplayFormat
    {
        return DateDisplayFormat::tryFrom((string) $this->settings->findDateFormat()) ?? DateDisplayFormat::Ymd;
    }

    /** Cadena vacia se trata igual que null: "volver al default". Un valor fuera del enum se rechaza. */
    public function setDateFormat(?string $format): void
    {
        $format = $format !== null ? trim($format) : null;

        if ($format === null || $format === '') {
            $this->settings->saveDateFormat(null);

            return;
        }

        $enum = DateDisplayFormat::tryFrom($format)
            ?? throw new \InvalidArgumentException(sprintf('Formato de fecha desconocido: "%s".', $format));

        $this->settings->saveDateFormat($enum->value);
    }

    /** B045: mismo criterio que getDateFormat() - inventa un default (H24) en vez de dejar la pantalla sin nada que mostrar. */
    public function getTimeFormat(): TimeDisplayFormat
    {
        return TimeDisplayFormat::tryFrom((string) $this->settings->findTimeFormat()) ?? TimeDisplayFormat::H24;
    }

    /** Mismo criterio que setDateFormat(). */
    public function setTimeFormat(?string $format): void
    {
        $format = $format !== null ? trim($format) : null;

        if ($format === null || $format === '') {
            $this->settings->saveTimeFormat(null);

            return;
        }

        $enum = TimeDisplayFormat::tryFrom($format)
            ?? throw new \InvalidArgumentException(sprintf('Formato de hora desconocido: "%s".', $format));

        $this->settings->saveTimeFormat($enum->value);
    }

    public function recordSchedulerTick(\DateTimeImmutable $now): void
    {
        $this->settings->saveSchedulerLastTick($now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }

    /** Whether the cron has run in the last $seconds (UTC clock). */
    public function schedulerRanWithin(int $seconds): bool
    {
        $tick = $this->settings->findSchedulerLastTick();

        return $tick !== null && (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->getTimestamp() - (new \DateTimeImmutable($tick, new \DateTimeZone('UTC')))->getTimestamp() <= $seconds;
    }

    /** A stored UTC moment ('Y-m-d H:i:s') as the instance's own clock shows it, or null. */
    public function localMoment(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }

        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone($this->timeZone()))
            ->format('Y-m-d H:i');
    }

    public function timeZone(): string
    {
        return $this->getTimeZone() ?? date_default_timezone_get();
    }

    /** Null si nunca se configuró: el sistema usa entonces la zona del servidor. */
    public function getTimeZone(): ?string
    {
        $value = $this->settings->findTimeZone();

        return $value !== null && in_array($value, \DateTimeZone::listIdentifiers(), true) ? $value : null;
    }

    /** Cadena vacía vuelve a la zona del servidor. Un identificador desconocido se rechaza. */
    public function setTimeZone(?string $timeZone): void
    {
        $timeZone = $timeZone !== null ? trim($timeZone) : null;

        if ($timeZone === null || $timeZone === '') {
            $this->settings->saveTimeZone(null);

            return;
        }

        if (!in_array($timeZone, \DateTimeZone::listIdentifiers(), true)) {
            throw new \InvalidArgumentException(sprintf('Zona horaria desconocida: "%s".', $timeZone));
        }

        $this->settings->saveTimeZone($timeZone);
    }
}
