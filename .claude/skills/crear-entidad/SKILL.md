---
name: crear-entidad
description: Crea una entidad de negocio nueva en xPlaya (tabla física, campos base, etiquetas, permisos por defecto y entrada de menú). Úsala cuando un requerimiento pida registrar algo nuevo ("necesito llevar proveedores", "agrega un módulo de contratos").
---

# Crear una entidad

> **Commit base de esta receta:** `0176ad6`. Lo marcado _(inferido)_ lo deduje leyendo el código; el resto sale de DocBlocks, de `CLAUDE.md` o de configuración. Contexto general en `docs/EXTENDING.md`; símbolos en `docs/CODEMAP.md`.

## Cuándo usarla

Cuando el requerimiento introduce un concepto de negocio que no existe (Proveedor, Contrato, Reclamo). Si solo falta un dato sobre algo que ya existe, usa `agregar-campo`.

## Antes de empezar: lo que decide el dueño

Pregunta si no está claro; no lo asumas.

1. **Nombre.** Singular, PascalCase, sin espacios ni tildes: `Vendor`, `Contract`. Es el nombre lógico; no se renombra después. La etiqueta visible (con tildes y espacios) va aparte en `--label`.
2. **¿Lleva "usuario asignado" y "equipo"?** Por defecto sí. Dicen quién es dueño del registro y habilitan los alcances `own` y `team` de los permisos. Se desactivan solo para una entidad auxiliar sin dueño.
3. **¿El listado abre directo en edición?** Por defecto no (abre el detalle de solo lectura).

## Pasos

1. Elige el nombre lógico (`Vendor`) y el nombre de tabla **sin prefijo** en snake_case (`vendor`). El prefijo (`xplaya_`) lo pone el motor.
2. Verifica que el nombre no esté tomado: no puede coincidir con una entidad definida en código (`User`, `Team`, `Role`, `Task`, `Label`) ni con una existente.
3. Crea la entidad (desde `backend/`):

   ```
   php bin/console xplaya:schema:create-entity Vendor vendor --label="Proveedor" --label-plural="Proveedores"
   ```

   Opciones: `--no-own-scope`, `--no-team-scope`, `--editable-by-default`.
   También se puede desde la web: `/admin/schema/entities/new` (requiere `ROLE_ADMIN`).
4. Comprueba el resultado (sección siguiente).
5. Agrega los campos de negocio con la receta `agregar-campo`.
6. Da permisos a los roles que lo necesiten con la receta `configurar-permiso`.

## Qué crea el comando (verificado en `SchemaSynchronizer::createEntity()`, `Admin/SchemaSynchronizer.php:128`)

En este orden: la tabla física `xplaya_vendor` con sus columnas de sistema → la fila de definición de entidad → la fila de catálogo `xplaya_entity_type` → los campos `name` (texto) y `detail` (texto largo) → las etiquetas "Nombre" y "Detalle" → marca la entidad como lista → otorga `create/read/edit/delete = all` a todo rol con `grantsFullEntityAccess` → agrega un ítem al final del menú → siembra la etiqueta de la entidad y su plural.

Un rol **sin** `grantsFullEntityAccess` no recibe nada: "sin establecer deniega".

## Archivos involucrados

No se edita ninguno. Para referencia: `Admin/SchemaSynchronizer.php::createEntity()`, `Command/CreateEntityCommand.php`, `Http/Controller/SchemaCreateEntityPageController.php`.

## Registro

Ninguno. La entidad se descubre desde la base (`DbEntityMetaProvider`); no hay clase PHP ni entrada en `services.yaml`. El catálogo se invalida solo al terminar el comando.

## Ejemplo completo: Proveedor

```
php bin/console xplaya:schema:create-entity Vendor vendor --label="Proveedor" --label-plural="Proveedores"
php bin/console xplaya:schema:add-field Vendor taxId tax_id string --label="RUT" --personal-data
```

Resultado esperado:
- Existe la tabla `xplaya_vendor`.
- `/admin/schema/entities` la lista en la pestaña **Usuario**.
- El menú lateral muestra "Proveedores".
- Un usuario con un rol `grantsFullEntityAccess` entra a `/entities/Vendor` y puede crear registros.

## Verificar

- `/entities/Vendor` carga sin error para un usuario con acceso.
- Para un usuario sin rol con permiso sobre `Vendor`: acceso denegado (es lo correcto).
- `php bin/console debug:container` no hace falta: no hay servicios nuevos.

## Qué no hacer

- No escribas `CREATE TABLE` a mano ni crees la tabla fuera del comando.
- No agregues llaves foráneas (regla 8).
- No edites nada de `packages/xplaya-core/` para esto (regla 7).
- No uses `DELETE`: una entidad se borra de forma lógica desde la web y no se puede reactivar.

## Variante no recomendada: entidad definida en código _(inferido)_

Existe el mecanismo (una subclase de `EntityDefinition` en `backend/src/Custom/Entity/` se etiqueta sola como `xplaya.entity`), pero **no lo uses salvo que el dueño lo pida expresamente**: no crea la tabla, ni la fila de `xplaya_entity_type`, ni los permisos, ni el menú; todo eso habría que hacerlo a mano (y el SQL va en `database/migraciones/`, regla 15). `Custom/Entity/` está vacío en el repositorio: no hay ejemplo trabajado. El camino por comando existe precisamente para evitar esto.

## Replicar en otra instancia _(inferido)_

El esquema creado vive solo en la base de esa instancia. No encontré un mecanismo de exportación: para repetirlo en otra instancia, vuelve a ejecutar los mismos comandos.
