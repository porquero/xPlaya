# 100 · El estado de una tarea es una lista administrable

**Pedido:** en `Task`, el campo `status` no tenía el botón «Valores» que sí tienen los campos Lista nuevos.

**Causa:** `status` estaba declarado en `TaskDefinition` (código) y su columna era un `ENUM('not_started','in_progress','completed','deferred')` de MariaDB. Ese campo no tiene fila en `xplaya_field_definition`, y la pantalla «Valores» solo existe para campos con fila ahí. Además, la base de datos rechazaba cualquier valor fuera de los cuatro.

**Qué cambia:**

- La columna `xplaya_task.status` pasa a `VARCHAR(100) NOT NULL DEFAULT 'not_started'`.
- Se siembra el campo (`fd-task-status`) y su catálogo: Sin iniciar, En curso, Completada, Pospuesta, con color. Desde «Valores» se renombran, se colorean y se agregan valores nuevos. El código de cada valor sigue siendo inmutable.
- `CompositeEntityMetaProvider::withExtraFields()` ahora deja que un campo extra con el mismo nombre que uno del código **lo reemplace en su misma posición**, sin duplicarlo y sin moverlo en los layouts. Antes solo agregaba al final. `TaskDefinition` conserva su declaración de `status` como base.

**Migración:** `database/migraciones/100-task-status-lista-administrable.sql`. Requiere que `Task` ya tenga su fila `ed-task` (migración 93). `database/schema.sql` ya refleja la forma final.

**Cómo se aplica a otra entidad de código:** un campo `Enum` de código se vuelve administrable con los mismos tres pasos: pasar la columna a `VARCHAR`, sembrar su fila de `field_definition` con el mismo nombre lógico y sembrar el catálogo.
