<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Storage/serialization shape of a field, independent of both the SQL
 * column type and any future frontend widget. Kept intentionally small -
 * this is metadata for the access layer and API payloads, not a full type
 * system.
 *
 * B045: Date y Time son columnas SQL REALES (DATE/TIME,
 * Infrastructure\Persistence\SchemaGateway::sqlTypeFor()) distintas de
 * DateTime - deliberadamente NO el mismo patrón que Teléfono/Correo/Link
 * (Access\Meta\FieldFormat, una pista de formato sobre el MISMO storage
 * VARCHAR). Un "campo fecha con configuración de formato" que reusara
 * DateTime para los tres casos (fecha, hora, fecha y hora) fue evaluado y
 * descartado: a diferencia de Teléfono/Correo/Link, que comparten
 * storage idéntico, una fecha sin hora y una hora sin fecha necesitan
 * columnas físicas distintas para no arrastrar un componente que la
 * captura nunca tuvo (una Fecha guardada en una columna DATETIME
 * necesita, igual, decidir qué hora inventarle) - así que sí ameritan un
 * FieldType propio cada una, con su ALTER TABLE real. Ver
 * Access\Meta\DatePrecision para el eje MÁS chico (fecha completa vs.
 * solo mes/año) que sí comparte columna (DATE) y por eso se resuelve como
 * una pista de formato, no como un FieldType nuevo.
 *
 * @api
 */
enum FieldType: string
{
    case Id = 'id';
    case String = 'string';
    case Text = 'text';
    case Int = 'int';
    case Decimal = 'decimal';
    case Bool = 'bool';
    case DateTime = 'datetime';
    case Date = 'date';
    case Time = 'time';
    case Enum = 'enum';
    case Matrix = 'matrix';

    /** One uploaded file: the column holds the id of its row in the file table. */
    case File = 'file';

    /**
     * Several uploaded files in one field: the column holds their ids (see
     * FileList). Same rules as File for who may upload, read and reference.
     */
    case Files = 'files';
}
