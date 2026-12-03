<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * Un valor de un campo no pasa una validación de forma. Lleva el campo para
 * que quien tiene acceso a las etiquetas pueda mostrar su nombre visible en
 * vez del nombre lógico (messageFor); el mensaje propio (getMessage) sigue
 * sirviendo donde no hay etiquetas, como la API.
 *
 * @api
 */
abstract class FieldValueException extends AccessException
{
    /** Lo completa RowMapper::toColumns(), que es quien conoce la entidad. */
    public string $entityType = '';

    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }

    /** El mismo mensaje con la etiqueta visible del campo en lugar de su nombre lógico. */
    abstract public function messageFor(string $fieldLabel): string;
}
