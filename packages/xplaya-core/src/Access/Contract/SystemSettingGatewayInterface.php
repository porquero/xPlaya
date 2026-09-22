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
}
