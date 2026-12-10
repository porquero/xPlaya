<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\AiConfigurationInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;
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
final class SystemSettingsAdministrator implements AiConfigurationInterface
{
    /** Suggested model per provider, only a hint in the screen. */
    public const AI_SUGGESTED_MODELS = ['claude' => 'claude-sonnet-5-5', 'openrouter' => 'anthropic/claude-sonnet-4.6'];
    public const AI_PROVIDERS = ['claude' => 'Claude (Anthropic)', 'openrouter' => 'OpenRouter'];

    public function __construct(
        private readonly SystemSettingGatewayInterface $settings,
        private readonly SecretCipherInterface $cipher,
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
