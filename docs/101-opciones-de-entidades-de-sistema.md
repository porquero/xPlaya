# 101 · Opciones de las entidades de sistema

**Pedido:** que el botón «Opciones» de `/admin/schema/entities/{Entidad}` (que reúne las opciones sí/no de una entidad) también exista en las entidades de sistema.

**Qué cambia:**

- Una entidad definida en código (Task, Role, Label, Account…) muestra «Opciones» con: **Personalización habilitada**, **Editable por defecto** e **Historial de actividad**. Su **Alcance** (usuario asignado, equipos) se muestra pero no se cambia: los campos que ese alcance necesita viven en el código.
- Lo que se elige se guarda como una **excepción** a lo que dice la clase, en dos columnas nuevas de `xplaya_entity_definition`: `edit_by_default_override` y `records_history_override`. `NULL` significa seguir a la clase. Elegir el mismo valor que ya tiene la clase no guarda nada, así la entidad sigue acompañando los cambios del código.
- `CompositeEntityMetaProvider` aplica esas excepciones al `EntityMeta` de la entidad de código, después de sumarle sus campos extra.
- Una entidad de sistema que nunca se abrió a personalización recibe su fila en `xplaya_entity_definition` al guardar por primera vez (las excepciones necesitan dónde vivir). Esa fila queda con la personalización según lo que marques.

**Migración:** `database/migraciones/101-opciones-de-entidades-de-sistema.sql`. Ninguna entidad cambia de comportamiento al migrar, porque ambas columnas nacen en `NULL`.
