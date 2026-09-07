# 23 — Campos por defecto en entidades nuevas

Bug reportado por Cristian: al crear una entidad desde el Entity Manager
(docs/17), el listado (`/entities/{tipo}`) no mostraba nada — ni una sola
columna, solo el ícono de "Editar" por fila.

## La causa

`SchemaSynchronizer::createEntity()` (docs/10 §7) provisiona una tabla
con **solo columnas de sistema**: `id`, `created_at`, `modified_at`,
`created_by_id`, `modified_by_id`, `assigned_user_id` (si aplica) y
`deleted` — cero campos de negocio. `DbEntityMetaProvider::toMeta()`, que
es quien arma el `Layout` de cualquier entidad creada por el Entity
Manager, construye `listFields`/`detailFields` a partir de los campos de
negocio que encuentra en `field_definition` — no hay ningún fallback a
una columna de sistema. Una entidad recién creada no tiene ninguno, así
que `listFields` queda vacío, y `entity/list.html.twig` (que itera
`columns` para las cabeceras y las celdas) no tiene nada que dibujar
salvo la columna de acciones, que siempre está.

## El arreglo

`createEntity()` ahora provisiona dos campos de negocio por defecto,
inmediatamente después de crear la fila de `entity_definition` y antes de
marcar la entidad lista:

- **`name`** (`FieldType::String` → `VARCHAR(255)`), anulable.
- **`detail`** (`FieldType::Text` → `TEXT`), anulable — no podría ser
  `NOT NULL` de todos modos: `addField()` ya rechaza esa combinación
  porque MySQL/MariaDB no admite un `DEFAULT` en columnas `TEXT` (docs/10
  §2).

Usa la misma `provisionField()` (DDL primero, metadata después) que
`addField()` y `createRelation()` (docs/20) ya usan — no hay un tercer
camino para crear un campo, solo un tercer llamador. Como
`DbEntityMetaProvider` deriva el layout de `field_definition`
dinámicamente, esto alcanza para que el listado y el detalle muestren
`name`/`detail` sin tocar `Layout` a mano ni ninguna plantilla — la
misma razón por la que, antes de este arreglo, el listado se quedaba
vacío en primer lugar.

`name` queda anulable en vez de `NOT NULL` con un default: forzar un
default arbitrario (`''`) para un campo que por naturaleza es distinto en
cada fila no parecía mejor que dejarlo anulable y mostrar "—" en las
filas sin nombre todavía (mismo criterio que ya usa `entity/detail.html.twig`
para cualquier valor vacío).

## Una consecuencia a tener en cuenta

`DbEntityMetaProvider::toMeta()` pone **todos** los campos de negocio en
`listFields`, sin distinguir "para el listado" de "solo para el
detalle" — a diferencia de las 6 `*Definition` de código (Account,
Contact, etc.), que declaran las dos listas a mano y curan cuáles
columnas aparecen en cada una. Esto significa que `detail` (potencialmente
texto largo) también va a aparecer como columna en el listado, no solo en
el detalle — una limitación que ya existía en `DbEntityMetaProvider` antes
de este capítulo (cualquier campo agregado con `addField()` ya tenía este
mismo efecto), no algo nuevo que este arreglo introduce. Si se vuelve
molesto en la práctica, la solución sería que `DbEntityMetaProvider`
decida qué campos van a `listFields` con algún criterio (por ejemplo,
excluir `FieldType::Text`) — lo dejo anotado en vez de decidirlo yo.

## Alcance

Solo hacia adelante, igual que docs/22: una entidad que ya se creó sin
`name`/`detail` (como "pqr" antes de este arreglo) no los recibe
retroactivamente. Se le pueden agregar a mano desde "Agregar campo" en el
Entity Manager — eso ya funcionaba antes de este capítulo.

## Verificación

1. Crear una entidad nueva desde `/admin/schema/entities/new`.
2. Confirmar en `information_schema.columns` (o en el formulario de
   "Agregar campo", que ahora debería rechazar `name`/`detail` por
   "already exists") que la tabla nueva tiene columnas `name` y `detail`
   además de las de sistema.
3. Crear un registro de esa entidad con un nombre desde
   `/entities/{tipo}/new` y confirmar que el listado (`/entities/{tipo}`)
   ahora muestra una columna con ese nombre, enlazada al detalle — no
   solo el ícono de "Editar".
4. Confirmar que el detalle del registro también muestra `Detail` (aunque
   esté vacío, como "—").
