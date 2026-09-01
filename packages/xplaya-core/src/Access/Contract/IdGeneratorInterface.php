<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * De dónde sale el id de un registro nuevo.
 *
 * Existe por la misma razón que EntityMetaProviderInterface: el motor
 * declara lo que necesita y otro lo satisface. Hasta que deptrac lo hizo
 * fallar, DataAccess llamaba a Infrastructure\IdGenerator::generate() de
 * forma estática, y eso tenía dos costos que no se veían:
 *
 *  - Access quedaba dependiendo de Infrastructure, que es la frontera que
 *    justamente hace posible publicar xplaya/access por separado
 *    (docs/11 §4). Una violación silenciosa, porque compilaba igual.
 *  - Una llamada estática no se puede sustituir en un test, así que no hay
 *    manera de fijar el id de un registro creado y afirmar sobre él.
 *
 * El formato del id -longitud, alfabeto- NO es asunto de esta interfaz.
 * Acá solo se pide una cadena única; la forma la decide la implementación,
 * y por eso un cliente puede pasar a ULID o UUIDv7 sin tocar el motor.
 */
interface IdGeneratorInterface
{
    public function generate(): string;
}
