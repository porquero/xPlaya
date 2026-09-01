---
title: Definición de entidades - Clase, Modelo, Layout, i18n
fecha: 2026-09-01
---

# 1. El principio: el motor solo conoce `EntityMeta`

Esto era una nota al pie y pasa a ser el principio del que cuelga todo lo demás:

> **`ScopeResolver`, `FieldSecurity`, `DataAccess` y `RowMapper` dependen únicamente de `EntityMeta`, nunca de `EntityDefinition`.**

El origen de la definición es intercambiable sin tocar el motor de permisos. Hoy ese origen es una clase PHP escrita a mano por entidad; en la Fase 2 serán filas de `entity_definition` / `field_definition` leídas en runtime. El motor no puede notar la diferencia, porque lo único que recibe es el value object.

**Cuando escribiste esta directriz, el enunciado todavía era falso en el código.** Yo lo había redactado como nota al pie describiendo una intención, y el motor en realidad llamaba `$definition->table()`, `->fields()`, `->securableFields()`, `->fieldByLogicalName()` — todos métodos de `EntityDefinition`. El seam real era la clase abstracta, no `EntityMeta`. Era una diferencia con consecuencias: con ese diseño, una entidad creada en runtime en la Fase 2 tendría que ser una subclase de `EntityDefinition` construida desde filas — funciona, pero invita a poner lógica en subclases que el origen de base de datos no puede expresar, y deja al motor atado a una jerarquía de herencia.

Ratificado el principio, lo hice cierto:

- `EntityMeta` pasó de ser un puñado de banderas a llevar toda la metadata: campos, relaciones, layout, y las búsquedas sobre esos datos (`columnFor`, `securableFields`, `personalDataFields`...). No tiene ningún comportamiento que necesite base de datos, contenedor o autoloader para responder — cualquiera de esas cosas volvería a atar el motor a un origen concreto, que es exactamente lo que existe para evitar.
- El vocabulario de la metadata (`FieldDefinition`, `FieldType`, `FieldVisibility`, `Layout`, `RelationDefinition`, `RelationType`) se movió de `Domain\Entity` a **`Access\Meta`**: es la forma del contrato que el motor consume, no una clase de dominio. Vive con el motor y no con el esquema a propósito — el consumidor declara lo que necesita (docs/11 §2).
- `EntityDefinition` quedó reducido a lo que es — **una fuente**. Su única superficie hacia el resto del sistema es `toMeta()`, y es `final` para que nadie la sortee.
- `Access\Contract\EntityMetaProviderInterface` es cómo el motor pide metadata. La Fase 2 implementa esa interfaz leyendo tablas; nada más cambia.

Verificable de un vistazo, que es la prueba de que dejó de ser aspiracional: los `use` de `Access/**/*.php` no contienen ni una sola referencia a `Schema`. `deptrac.yaml` lo hace fallar el build si vuelve.

# 2. Inmutabilidad del nombre lógico y del tipo

**Una vez que la entidad tiene filas, el nombre lógico y el tipo de dato de un campo son inmutables. Sin excepciones — ni para el administrador, ni para nadie con acceso al sistema.**

No es fricción de interfaz, es un invariante. La razón es que sin llaves foráneas declarativas no hay nada en la base que impida la corrupción silenciosa: `role_permission_field.field` guarda el nombre lógico como texto, y las claves de i18n también. Renombrar `creditLimit` deja huérfanas todas las filas de permiso que lo mencionan — y como el criterio es que un campo sin excepción se hereda, esas filas huérfanas no fallan: **dejan de restringir**. Un renombre convertiría un campo restringido en visible, sin error, sin log, sin nadie enterándose.

Y hay una diferencia con EspoCRM que hace la restricción más necesaria acá, no menos: Espo tiene una puerta trasera de filesystem donde alguien con criterio técnico puede arreglar a mano lo que la UI rompió. xPlaya no la tiene — todo pasa por el mismo camino. Sin escape hatch, la restricción tiene que ser un invariante real del sistema, no una advertencia en un formulario.

El tipo de dato sigue la misma lógica por otra vía: cambiarlo exige `MODIFY COLUMN`, que reconstruye la tabla (ver docs/10), y una conversión con pérdida no tiene vuelta atrás.

Lo que sí se puede cambiar libremente: la etiqueta visible (vive en i18n, no en el esquema), el layout, los permisos, y si el campo es dato personal.

# 3. `Deprecated`: cómo se cambia un tipo sin `MODIFY COLUMN`

Que el tipo sea inmutable no puede significar que el administrador quede atrapado. La salida es *expand and contract*, con la contracción explícita, y necesita un cuarto estado en `FieldVisibility`:

| Estado | Gobernado por rol | En el payload |
|---|---|---|
| `Standard` | sí | si el rol lo alcanza |
| `Deprecated` | **no** — ningún rol puede reconcederlo | **nunca** |
| `System` | no | siempre |
| `Internal` | no | nunca |

El flujo: se crea el campo nuevo con el tipo correcto → un job de backfill copia y convierte → se repuntan las referencias (layout, permisos, i18n) → el campo viejo pasa a `Deprecated`. **Su columna y sus datos siguen ahí**: oculto, no borrado, hasta que el administrador confirme el retiro. Si la conversión salió mal, el original está intacto.

Un detalle que apareció al implementarlo y vale como advertencia general: `RowMapper` decidía qué incluir en el payload por exclusión —"salta Internal, salta enmascarado"—, así que la cuarta visibilidad **cayó dentro del payload sin que nadie la nombrara**. Lo reescribí como lista de inclusión: un campo entra por una razón positiva y explícita. Un `match` sobre el enum obliga a que agregar un estado quinto sea una decisión consciente en vez de un descuido.

# 4. El problema que señalaste

En EspoCRM, una entidad se define repartida entre varios archivos JSON: `entityDefs/{Entity}.json` (campos y relaciones), `clientDefs/{Entity}.json` (comportamiento de frontend), `scopes/{Entity}.json` (si tiene ACL, si es un stream, etc.), `recordDefs/{Entity}.json`, y un `layouts/{Entity}/{list,detail,...}.json` por cada vista. Añadir o ajustar una entidad significa tocar entre 5 y 8 archivos que viven en carpetas distintas. Tu observación - que esto es redundante y limitante, y que debería ser "manejable desde su clase" - es correcta y coincide con una crítica común al propio EspoCRM.

# 5. La solución: una clase PHP por entidad

Cada una de las 6 entidades fijas ahora tiene un único archivo en `packages/xplaya-core/src/Schema/Definition/{Entity}Definition.php` que concentra 3 de tus 4 piezas:

- **Clase**: la clase PHP misma (`AccountDefinition extends EntityDefinition`), con su `name()`, `table()` y `relations()`.
- **Modelo**: el método `fields()`, que declara cada campo con su nombre lógico (camelCase), su columna física (snake_case), su tipo y su visibilidad (ver más abajo).
- **Layout**: el método `layout()`, que declara qué campos aparecen en la vista de lista y en la de detalle, y en qué orden.

La 4ª pieza, **i18n**, queda deliberadamente FUERA de la clase, como ya estaba (`Resources/i18n/{locale}/{Entity}.json`). La razón: texto traducido es un dato que edita alguien sin tocar código - un traductor, o tú mismo revisando una etiqueta - no una decisión de programación. Meterlo en la clase PHP significaría que agregar un idioma requiere un deploy. Esto es exactamente el mismo principio que ya vale para `entity_type` (dato, no código).

Resultado concreto: donde EspoCRM necesita ~7 archivos para definir "Account", este proyecto necesita 1 archivo PHP (`AccountDefinition.php`, 60 líneas) + los JSON de i18n que ya existían.

# 6. camelCase / snake_case

Ya que declarar el modelo de una entidad significaba escribir su lista de campos en un solo lugar, ese es también el lugar correcto para resolver tu otra instrucción pendiente: `FieldDefinition` (`packages/xplaya-core/src/Access/Meta/FieldDefinition.php`) es la ÚNICA clase que conoce ambos nombres de un campo:

```php
new FieldDefinition('creditLimit', 'credit_limit', FieldType::Decimal, FieldVisibility::Standard)
//   ^ nombre lógico (camelCase)  ^ columna física (snake_case)
```

A partir de ahora, **todo lo que no sea la capa de persistencia habla en camelCase**: `role_permission_field.field` (ver `database/seed_demo.sql`, ya actualizado), las claves de los diccionarios i18n (ver `Resources/i18n/*/Account.json`, ya actualizado), y lo que `DataAccess` devolverá en sus payloads cuando exista. Solo `Infrastructure/Persistence` debería volver a ver un nombre snake_case - `EntityDefinition::columnFor()`/`logicalNameFor()` son la única puerta de traducción entre ambos mundos, exactamente como el ORM de EspoCRM.

# 7. Las categorías de `FieldVisibility`

Al escribir el modelo de las 6 entidades apareció una distinción que `role_permission_field` por sí solo no resuelve bien: no todos los campos deberían ser configurables por rol de la misma manera.

- **`Standard`**: un campo de negocio normal (`creditLimit`, `industry`, `assignedUserId`) - sujeto a `FieldSecurity`, default-deny si ningún rol lo declara. Es la única categoría que `role_permission_field` puede referenciar.
- **`System`**: campos de auditoría (`id`, `createdAt`, `modifiedAt`, `createdById`, `modifiedById`, `deleted`) - siempre visibles, ningún rol puede ocultarlos individualmente. Así funciona EspoCRM: estos campos ni siquiera aparecen como fila configurable en su grilla de permisos de campo.
- **`Internal`**: nunca sale de la capa de acceso por el camino genérico de CRUD, sin importar el rol - hoy solo `User.passwordHash`. Ni siquiera Administrator lo ve a través de `DataAccess::find()`; solo un futuro módulo de autenticación, acotado, tocaría ese campo directamente.

Esto evita un caso real que habría sido incómodo sin esta categoría: sin `Internal`, `passwordHash` sería un campo `Standard` más, y bastaría con que alguien creara sin querer una fila `role_permission_field` con `can_read=1` para exponerlo por la API genérica. Con `Internal`, esa fila ni siquiera se considera - `FieldSecurity`/`EntityDefinition::securableFields()` la ignoran por diseño.

# 8. Qué queda igual

`EntityMeta` (el contrato que ya tenían `ScopeResolver`/`FieldSecurity`/`DataAccess`, aprobado en la revisión anterior) no cambió de forma - `EntityDefinition::toMeta()` es el único puente entre ambos mundos, así que esas tres piezas nunca necesitan saber que `EntityDefinition` existe. Si el futuro Entity Manager (Fase 2) reemplaza estas clases hand-written por definiciones generadas desde una tabla de metadata, nada fuera de `Schema/EntityRegistry.php` debería enterarse.
