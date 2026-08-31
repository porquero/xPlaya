---
title: Definición de entidades - Clase, Modelo, Layout, i18n
fecha: 2026-08-29
---

# El problema que señalaste

En EspoCRM, una entidad se define repartida entre varios archivos JSON: `entityDefs/{Entity}.json` (campos y relaciones), `clientDefs/{Entity}.json` (comportamiento de frontend), `scopes/{Entity}.json` (si tiene ACL, si es un stream, etc.), `recordDefs/{Entity}.json`, y un `layouts/{Entity}/{list,detail,...}.json` por cada vista. Añadir o ajustar una entidad significa tocar entre 5 y 8 archivos que viven en carpetas distintas. Tu observación - que esto es redundante y limitante, y que debería ser "manejable desde su clase" - es correcta y coincide con una crítica común al propio EspoCRM.

# La solución: una clase PHP por entidad

Cada una de las 6 entidades fijas ahora tiene un único archivo en `backend/core/Domain/Entity/{Entity}Definition.php` que concentra 3 de tus 4 piezas:

- **Clase**: la clase PHP misma (`AccountDefinition extends EntityDefinition`), con su `name()`, `table()` y `relations()`.
- **Modelo**: el método `fields()`, que declara cada campo con su nombre lógico (camelCase), su columna física (snake_case), su tipo y su visibilidad (ver más abajo).
- **Layout**: el método `layout()`, que declara qué campos aparecen en la vista de lista y en la de detalle, y en qué orden.

La 4ª pieza, **i18n**, queda deliberadamente FUERA de la clase, como ya estaba (`Resources/i18n/{locale}/{Entity}.json`). La razón: texto traducido es un dato que edita alguien sin tocar código - un traductor, o tú mismo revisando una etiqueta - no una decisión de programación. Meterlo en la clase PHP significaría que agregar un idioma requiere un deploy. Esto es exactamente el mismo principio que ya vale para `entity_type` (dato, no código).

Resultado concreto: donde EspoCRM necesita ~7 archivos para definir "Account", este proyecto necesita 1 archivo PHP (`AccountDefinition.php`, 60 líneas) + los JSON de i18n que ya existían.

# La pieza nueva que esto resuelve de paso: camelCase / snake_case

Ya que declarar el modelo de una entidad significaba escribir su lista de campos en un solo lugar, ese es también el lugar correcto para resolver tu otra instrucción pendiente: `FieldDefinition` (`backend/core/Domain/Entity/FieldDefinition.php`) es la ÚNICA clase que conoce ambos nombres de un campo:

```php
new FieldDefinition('creditLimit', 'credit_limit', FieldType::Decimal, FieldVisibility::Standard)
//   ^ nombre lógico (camelCase)  ^ columna física (snake_case)
```

A partir de ahora, **todo lo que no sea la capa de persistencia habla en camelCase**: `role_permission_field.field` (ver `database/seed_demo.sql`, ya actualizado), las claves de los diccionarios i18n (ver `Resources/i18n/*/Account.json`, ya actualizado), y lo que `DataAccess` devolverá en sus payloads cuando exista. Solo `Infrastructure/Persistence` debería volver a ver un nombre snake_case - `EntityDefinition::columnFor()`/`logicalNameFor()` son la única puerta de traducción entre ambos mundos, exactamente como el ORM de EspoCRM.

# La 3ra categoría que no pediste pero hizo falta: `FieldVisibility`

Al escribir el modelo de las 6 entidades apareció una distinción que `role_permission_field` por sí solo no resuelve bien: no todos los campos deberían ser configurables por rol de la misma manera.

- **`Standard`**: un campo de negocio normal (`creditLimit`, `industry`, `assignedUserId`) - sujeto a `FieldSecurity`, default-deny si ningún rol lo declara. Es la única categoría que `role_permission_field` puede referenciar.
- **`System`**: campos de auditoría (`id`, `createdAt`, `modifiedAt`, `createdById`, `modifiedById`, `deleted`) - siempre visibles, ningún rol puede ocultarlos individualmente. Así funciona EspoCRM: estos campos ni siquiera aparecen como fila configurable en su grilla de permisos de campo.
- **`Internal`**: nunca sale de la capa de acceso por el camino genérico de CRUD, sin importar el rol - hoy solo `User.passwordHash`. Ni siquiera Administrator lo ve a través de `DataAccess::find()`; solo un futuro módulo de autenticación, acotado, tocaría ese campo directamente.

Esto evita un caso real que habría sido incómodo sin esta categoría: sin `Internal`, `passwordHash` sería un campo `Standard` más, y bastaría con que alguien creara sin querer una fila `role_permission_field` con `can_read=1` para exponerlo por la API genérica. Con `Internal`, esa fila ni siquiera se considera - `FieldSecurity`/`EntityDefinition::securableFields()` la ignoran por diseño.

# Qué queda igual

`EntityMeta` (el contrato que ya tenían `ScopeResolver`/`FieldSecurity`/`DataAccess`, aprobado en la revisión anterior) no cambió de forma - `EntityDefinition::toMeta()` es el único puente entre ambos mundos, así que esas tres piezas nunca necesitan saber que `EntityDefinition` existe. Si el futuro Entity Manager (Fase 2) reemplaza estas clases hand-written por definiciones generadas desde una tabla de metadata, nada fuera de `Domain/Entity/EntityRegistry.php` debería enterarse.
