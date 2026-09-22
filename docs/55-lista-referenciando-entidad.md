# 55 · Campo Lista: referenciar una entidad para poblar las opciones (B034)

Pedido de Cristian, verbatim: "Campo tipo Lista: opción de referenciar una
entidad para listar" / "opción de referenciar una entidad para poblar las
opciones (lookup dinámico contra los registros de esa entidad, en vez del
catálogo estático de valores que hoy tiene `Enum`, B007)".

## El problema

Un campo `Enum` ("Lista") administrado saca sus opciones de
`xplaya_field_enum_value` (B007) - un catálogo que un administrador carga
a mano, valor por valor, desde la pantalla "Valores". Eso alcanza para una
lista fija ("Estado": Nueva/En curso/Cerrada), pero no sirve cuando las
opciones deberían ser los REGISTROS de otra entidad ("Sucursal", "Oficina",
"Categoría"): cada vez que se crea una sucursal nueva habría que ir a
cargarla a mano en el catálogo del campo, duplicando datos que ya existen
en otro lado.

## Por qué no es simplemente una relación (B004)

xPlaya ya tiene un mecanismo para que un campo apunte a otra entidad: una
relación `BelongsTo` (`Admin\SchemaSynchronizer::createRelation()`), que se
edita con un buscador modal (`relation-picker-search` en `app.js`) pensado
para una entidad con muchos registros (Cuenta, Contacto). Ese buscador es
justamente lo que este pedido quiere EVITAR para un catálogo chico: la
idea es un `<select>` de toda la vida, con todas las opciones ya
visibles, sin tener que escribir para buscar. Por eso este mecanismo es
nuevo en vez de una variante de B004 - mismo espíritu ("referenciar otra
entidad") pero distinta UX, para el caso en que el target es chico
(decenas de registros, no miles).

## Diseño: reusar el patrón que ya usa `assignedUserId`

`Http\EntityFormFields::build()` ya resuelve `assignedUserId` con un
`<select>` cuyas opciones vienen de una consulta EN VIVO contra `User`,
armada por el controlador (`EntityCreatePageController`/
`EntityEditPageController::assignableUsers()`) - `EntityFormFields` en sí
nunca hace I/O, solo arma el widget con las opciones que ya le llegan
resueltas. B034 generaliza exactamente ese patrón a cualquier campo
`Enum` que declare una "entidad fuente", en vez de dejarlo como un caso
especial de `assignedUserId` únicamente.

- `FieldDefinition::$enumSourceEntity` (nuevo, al FINAL del constructor -
  ver más abajo por qué ahí y no junto a `$enumOptions`): nombre de la
  entidad fuente, o `null` para el catálogo estático de siempre.
  Mutuamente excluyente con `$enumOptions`: `Schema\DbEntityMetaProvider`
  solo puebla el catálogo estático cuando `enumSourceEntity` es `null`, así
  que ningún consumidor necesita chequear las dos cosas para saber cuál
  aplica.
- `xplaya_field_definition` gana la columna `enum_source_entity
  VARCHAR(60) NULL` - metadata pura, igual que `format`/`required`: nunca
  corre ALTER TABLE sobre la tabla de la entidad, la columna del campo
  sigue siendo el mismo `VARCHAR(100)` de siempre para `Enum`.
- `Admin\SchemaSynchronizer::setFieldEnumSource($entity, $field,
  ?$sourceEntity)`: valida que el campo sea `Enum`, no esté deprecated, y
  que `$sourceEntity` (si no es `null`) sea una entidad real - nada más.
  No borra el catálogo estático si el campo ya tenía uno: apagar la fuente
  (volver a `null`) lo revive tal cual estaba.
- `EntityCreatePageController`/`EntityEditPageController::
  enumSourceOptions()` (nuevo, mismo lugar y misma forma que
  `assignableUsers()`): por cada campo `Enum` con `enumSourceEntity`
  seteado, un `DataAccess::list($sourceEntity, ..., $actor)` con
  `limit: 200` (mismo límite que `assignableUsers()` - pensado para un
  catálogo chico, no para miles de registros) ordenado por el primer
  campo de listado de la entidad fuente, que es también la etiqueta de
  cada opción (`value` = id, `label` = ese campo) - el mismo campo que
  `relationLabels()` ya usa para resolver la etiqueta de un `BelongsTo`.
  Un actor sin Read sobre la entidad fuente, o una fuente sin registros
  todavía, deja el campo sin ninguna opción - degrada a texto libre, igual
  que un `Enum` con catálogo estático vacío.
- `EntityFormFields::build()` gana el parámetro `$enumSourceOptions`
  (mismo nombre, mismo lugar conceptual que `$assignableUsers`) y un
  branch nuevo, evaluado ANTES del catálogo estático (aunque los dos nunca
  compiten por el mismo campo).
- `EntityDetailPageController::enumSourceLabels()` (nuevo): resuelve, para
  el ÚNICO registro que se está mostrando, la etiqueta del valor guardado
  - como acá sí hay `DataAccess` y actor disponibles, es la única pieza de
  todo esto que hace I/O fuera de los controladores de alta/edición. Se
  suma (`+`) al mapa que ya arma `enumLabels()` para el catálogo estático,
  sin pisarse nunca porque son mutuamente excluyentes por campo.

## Por qué `$enumSourceEntity` va al FINAL del constructor de `FieldDefinition`

Todo `new FieldDefinition(...)` en el código (`Schema\DbEntityMetaProvider`
y cada `*Definition` de `Schema/Definition/`) pasa los argumentos
POSICIONALMENTE. Insertar un parámetro nuevo en el medio (por ejemplo,
junto a `$enumOptions`) habría corrido `$required`/`$requiredDefault` un
lugar en cada uno de esos call sites, en silencio, sin que PHP tire
ningún error - un bug del tipo que solo aparece en producción. Ponerlo al
final, como ya se hizo con `$requiredDefault` en su momento, es lo que
deja a todos esos call sites (que nunca pasan el argumento nuevo)
funcionando sin tocarlos.

## Pantalla: "Origen de las opciones" en la pantalla "Valores" ya existente

En vez de una pantalla nueva, la que ya administra el catálogo estático
(`/admin/schema/entities/{entity}/fields/{field}/enum-values`,
`SchemaFieldEnumValuesPageController`) suma una card arriba, "Origen de
las opciones", con un `<select>` de todas las entidades reconocidas menos
la propia (mismo criterio que "Nueva relación",
`SchemaAddRelationPageController::otherEntities()` - no es una limitación
técnica, es consistencia con esa pantalla hermana) y una opción "—
Catálogo manual —" para volver al modo de siempre. Un botón, un
controlador nuevo (`SchemaFieldEnumSourceController`, POST
`.../enum-source`), que redirige de vuelta a la misma pantalla "Valores".

Con una entidad fuente elegida, la card "Valores cargados" y el formulario
"Agregar valor" de abajo quedan atenuados (`opacity: .5; pointer-events:
none`, mismo criterio visual que un campo deprecated en
`field_type_change.html.twig`) - no se borra nada, solo se muestra que en
ese estado son inertes.

## Migración de datos

Un solo `ALTER TABLE ... ADD COLUMN` sobre `xplaya_field_definition`,
metadata pura - ningún campo `Enum` ya existente cambia de comportamiento
(la columna nueva nace `NULL` en todas las filas, que es exactamente
"catálogo estático, como siempre"). El SQL exacto está en
`database/migraciones/55-lista-referenciando-entidad.sql` (regla 15);
`database/schema.sql` ya refleja la forma final para una instalación
nueva.

## Deliberadamente fuera de esta primera versión

- Elegir a mano qué campo de la entidad fuente se usa como etiqueta (hoy
  siempre es el primero de su `listFields`, igual que `relationLabels()`).
- Un límite configurable distinto de 200 registros - para un catálogo más
  grande que eso, la relación `BelongsTo` con buscador (B004) sigue siendo
  la herramienta correcta.
- Resolver la etiqueta en la VISTA LISTA (`list.html.twig`) - hoy ni
  siquiera el catálogo estático de B007 lo hace ahí (muestra el valor
  crudo), así que esto queda al mismo nivel de pulido que ya existía,
  sin inventar una brecha nueva.
- Auto-completar/self-reference explícito (una entidad refiriéndose a sí
  misma, por ejemplo "Categoría padre") - la pantalla lo excluye por
  consistencia con "Nueva relación", no por ninguna limitación real; se
  puede relajar el día que alguien lo pida.

## Falta para probarlo

- Aplicar `database/migraciones/55-lista-referenciando-entidad.sql` en tu
  base real.
- `phpunit`/`deptrac` reales.
- En el navegador: crear (o usar) un campo Lista, entrar a "Valores",
  elegir una entidad en "Origen de las opciones", y confirmar que el alta
  y la edición de un registro muestran un `<select>` con los registros de
  esa entidad; que el detalle de un registro ya guardado muestra la
  etiqueta resuelta, no el id crudo; y que volver a "Catálogo manual" deja
  cualquier valor cargado antes exactamente como estaba.
