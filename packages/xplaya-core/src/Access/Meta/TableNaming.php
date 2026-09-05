<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Del nombre lógico de una tabla al nombre físico. Un solo lugar, como
 * EntityMeta::columnFor() lo es para las columnas (docs/04 §1).
 *
 * Existe para que instalar el bundle sobre una base que ya tiene tablas no
 * colisione por nombre: `user`, `role` y `task` son de los nombres más
 * disputados que hay, y una instalación sobre un proyecto anfitrión que ya
 * los use no falla de a poco, falla entera (docs/11 §5).
 *
 * DOS COSAS QUE IMPORTAN Y NO SE VEN:
 *
 * 1. El prefijo se CONCATENA en el SQL, no se liga como parámetro - un
 *    identificador nunca puede ser un placeholder. Por eso el constructor
 *    valida la forma en vez de confiar en que quien escribe el YAML se
 *    porte bien: es config, y la config de un cliente la edita gente que
 *    no leyó este archivo.
 *
 * 2. El valor tiene que coincidir con el de la base ya creada. Cambiarlo
 *    en un despliegue vivo no renombra nada: deja al motor consultando
 *    tablas que no existen. Es una decisión de instalación, no un ajuste.
 */
final class TableNaming
{
    /**
     * Vacío = sin prefijo, que es lo que hace EspoCRM. Sigue siendo válido
     * cuando la base es exclusiva de la instancia, y es lo que mantiene
     * legible un `SHOW TABLES`.
     */
    public function __construct(public readonly string $prefix = 'xplaya_')
    {
        if ($prefix !== '' && preg_match('/^[a-z][a-z0-9_]*_$/', $prefix) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'Prefijo de tabla inválido: "%s". Debe empezar por letra minúscula, '
                . 'contener solo [a-z0-9_] y terminar en guión bajo (p. ej. "xplaya_"), '
                . 'o ser cadena vacía.',
                $prefix,
            ));
        }
    }

    public function physical(string $logicalTable): string
    {
        return $this->prefix . $logicalTable;
    }

    /**
     * The inverse of physical() (docs/18) - needed the day something
     * already holds a physical table name (EntityMeta::$table, always
     * prefixed via EntityDefinition::toMeta()) but has to store it back
     * into entity_definition.table_name, which is logical by convention
     * (docs/10 §7). Throws rather than silently returning the input
     * unstripped - a caller passing something that was never physical to
     * begin with is a bug worth surfacing, not a table to guess at.
     */
    public function logical(string $physicalTable): string
    {
        if ($this->prefix === '') {
            return $physicalTable;
        }

        if (!str_starts_with($physicalTable, $this->prefix)) {
            throw new \InvalidArgumentException(sprintf(
                'Table "%s" does not start with the configured prefix "%s".',
                $physicalTable,
                $this->prefix,
            ));
        }

        return substr($physicalTable, strlen($this->prefix));
    }
}
