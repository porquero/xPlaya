<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Lee y escribe xplaya_system_setting - valores GLOBALES del sistema, una
 * fila unica (id fijo en 1), independiente de xplaya_entity_definition a
 * proposito: esto no es una entidad, no tiene ACL propia, no aparece en
 * /admin/schema. Admin\SystemSettingsAdministrator es el unico consumidor
 * (Http/Controller/SystemSettingsPageController es quien lo expone,
 * #[IsGranted('ROLE_ADMIN')] es el unico gate).
 *
 * Un metodo find/save DEDICADO por columna (findBaseCurrencyId()/
 * saveBaseCurrencyId(), en vez de un getSetting(string $key)/
 * setSetting(string $key, $value) generico) a proposito - mismo criterio
 * que SchemaGatewayInterface::updateFieldRequired()/
 * updateFieldEnumSourceEntity(): cada valor global es una columna tipada
 * explicita (B036, moneda base es la primera), nunca una bolsa de
 * claves/valores sin forma. Un valor global nuevo (idioma, decimales,
 * zona horaria, ...) suma su propio par find/save aca el dia que se
 * implemente, con su propio ALTER TABLE (regla 15).
 */
interface SystemSettingGatewayInterface
{
    /** Null si nunca se configuro ninguna moneda base - nunca inventa un default. */
    public function findBaseCurrencyId(): ?string;

    /** Upsert de la fila unica (id=1) - null borra la moneda base configurada. */
    public function saveBaseCurrencyId(?string $currencyId): void;

    /**
     * B045: valor crudo de Access\Meta\DateDisplayFormat ('dmy'/'mdy'/
     * 'ymd'), o null si nunca se configuro - a diferencia de la moneda
     * base, Admin\SystemSettingsAdministrator::getDateFormat() SI inventa
     * un default acá (Ymd/ISO), asi que este null nunca llega tal cual a
     * ningun consumidor de listado/detalle.
     */
    public function findDateFormat(): ?string;

    /** Upsert de la fila unica (id=1) - null vuelve al default (Access\Meta\DateDisplayFormat::Ymd). */
    public function saveDateFormat(?string $format): void;

    /** B045: mismo criterio que findDateFormat() - valor crudo de Access\Meta\TimeDisplayFormat ('24h'/'12h'). */
    public function findTimeFormat(): ?string;

    /** Upsert de la fila unica (id=1) - null vuelve al default (Access\Meta\TimeDisplayFormat::H24). */
    public function saveTimeFormat(?string $format): void;

    /** Identificador de zona horaria (por ejemplo "America/Santiago"), o null si nunca se configuró. */
    public function findTimeZone(): ?string;

    /** When the scheduler last ran, in UTC ('Y-m-d H:i:s'), or null if it never has. */
    public function findSchedulerLastTick(): ?string;

    public function saveSchedulerLastTick(string $utcMoment): void;

    /** Upsert de la fila única (id=1) - null vuelve a la zona del servidor. */
    public function saveTimeZone(?string $timeZone): void;

    /**
     * The file storage settings as stored (the secret already encrypted):
     * driver, bucket, region, endpoint, accessKey, secret, prefix, maxMb and
     * extensions. A key is null when it was never set.
     *
     * @return array{driver: ?string, bucket: ?string, region: ?string, endpoint: ?string, accessKey: ?string, secret: ?string, prefix: ?string, maxMb: ?int, extensions: ?string}
     */
    public function findStorageSettings(): array;

    /** @param array{driver: ?string, bucket: ?string, region: ?string, endpoint: ?string, accessKey: ?string, secret: ?string, prefix: ?string, maxMb: ?int, extensions: ?string} $settings */
    public function saveStorageSettings(array $settings): void;

    /** AI provider chosen in the settings screen ('claude'/'openrouter'), or null. */
    public function findAiProvider(): ?string;

    public function findAiModel(): ?string;

    /** The key as stored (already encrypted), or null. */
    public function findAiApiKey(): ?string;

    /** One upsert for the three values; null clears each. The key must arrive already encrypted. */
    public function saveAiSettings(?string $provider, ?string $model, ?string $encryptedApiKey): void;

    /**
     * Storage keys of the uploaded brand images; a key is null while the
     * default image shipped with the system is the one in use.
     *
     * @return array{logoLight: ?string, logoDark: ?string, favicon: ?string}
     */
    public function findBranding(): array;

    /** @param array{logoLight: ?string, logoDark: ?string, favicon: ?string} $branding */
    public function saveBranding(array $branding): void;
}
