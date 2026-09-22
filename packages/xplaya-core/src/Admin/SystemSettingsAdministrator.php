<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\SystemSettingGatewayInterface;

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
final class SystemSettingsAdministrator
{
    public function __construct(
        private readonly SystemSettingGatewayInterface $settings,
    ) {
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
}
