# 18 — Personalizar entidades de sistema (`isCustomizable`)

Pedido de Cristian sobre docs/17: debía existir la forma de habilitar la
modificación de campos en entidades de sistema — al menos con un booleano
`isCustomizable`, como EspoCRM. Motivado por un caso real: intentar
agregarle un campo a `Account` desde `/admin/schema` fallaba con
`No entity named "Account" exists`, porque `SchemaSynchronizer` (docs/17
§5) solo reconocía entidades creadas por él mismo — `Account`, `Contact`,
`Task`, `User`, `Team` y `Role` son clases de código (`EntityRegistry`,
docs/04) y nunca tuvieron fila en `xplaya_entity_definition`.

## 1. El mecanismo

Un booleano nuevo, `is_customizable`, en `xplaya_entity_definition`
(default `1` — para una entidad creada de una con `createEntity()` es
exactamente lo mismo que ya implicaba `is_ready`). Cobra sentido real en
el caso nuevo: **una fila de extensión**, creada por
`SchemaSynchronizer::enableCustomization(string $name)`, que le da a una
entidad de código un ancla para que `addField()` funcione sobre ella —
sin correr `CREATE TABLE` (la tabla ya existe) ni volver a insertar en
`xplaya_entity_type` (esas seis ya están seedeadas ahí desde
`database/schema.sql` §1 — insertarlas de nuevo violaría su
`PRIMARY KEY(name)`). Tabla y alcance (`own`/`team`) se leen del propio
`EntityMeta` que ya devuelve `EntityRegistry` — no se piden por
formulario, para que no puedan quedar desincronizados de lo que dice el
código.

`SchemaSynchronizer::setCustomizable(string $name, bool $isCustomizable)`
apaga o prende el booleano sin tocar un solo `field_definition` — apagarlo
bloquea `addField()` de ahí en adelante, nunca deprecia ni borra un campo
ya agregado.

## 2. El invariante que había que tocar, con cuidado

`CompositeEntityMetaProvider::all()` tenía una regla explícita: un mismo
nombre reclamado por `EntityRegistry` (código) Y por
`entity_definition` (base) era un `\LogicException` incondicional — "dos
fuentes no deberían resolver en silencio a quién le toca". Esa regla
sigue en pie para un accidente real, pero `enableCustomization()` crea
exactamente esa superposición a propósito. La resolución:

- `createEntity()` ahora rechaza explícitamente un nombre que
  `EntityMetaProviderInterface` ya reconoce (antes no lo chequeaba en
  absoluto — un vacío preexistente que esta vuelta cerró de paso). Con
  esto, la ÚNICA forma de que un nombre quede en ambos lados es
  `enableCustomization()`, nunca un accidente.
- Con esa garantía, `CompositeEntityMetaProvider::all()` ya no lanza ante
  la superposición: llama a `DbEntityMetaProvider::findExtraFieldsFor()`
  (método nuevo) para traer SOLO los campos que la fila de extensión
  agregó — nunca sus columnas de sistema sintetizadas, que la entidad de
  código ya trae de las suyas — y arma un `EntityMeta` nuevo que es el de
  `EntityRegistry` más esos campos extra, mismo objeto para el resto del
  motor (`ScopeResolver`, `FieldSecurity`, `DataAccess` no notan la
  diferencia — docs/04 §1, intacto).

## 2.1. Para tu base ya existente

`xplaya_entity_definition` ya existe en tu instalación (docs/10 §7), pero
sin esta columna. Correr una vez antes de probar:

```sql
ALTER TABLE xplaya_entity_definition
  ADD COLUMN is_customizable TINYINT(1) NOT NULL DEFAULT 1 AFTER supports_team_scope;
```

## 3. Pantallas nuevas

- **`/admin/schema/entities/{entity}/customization/enable`** (POST): el
  botón "Habilitar personalización" que aparece en el detalle de una
  entidad de código todavía no gestionada.
- **`/admin/schema/entities/{entity}/customization/toggle`** (POST): el
  botón "Deshabilitar" / "Rehabilitar personalización" que aparece una
  vez que la entidad ya es gestionada (por cualquiera de los dos caminos).
- `/admin/schema/entities/{entity}/fields/new` ahora distingue tres
  estados en vez de dos: nunca habilitada (`isCustomizable() === null`),
  deshabilitada (`=== false`, con su propio mensaje — "rehabilitala") y
  habilitada (`=== true`, el formulario de siempre).

## 4. Qué NO cambió

- `SchemaSynchronizer::addField()` sigue siendo la única puerta de
  escritura — el chequeo de `is_customizable` se agregó ahí mismo, antes
  de tocar `field_definition` o correr DDL, así que la consola
  (`xplaya:schema:add-field`) hereda la misma protección sin tocarla.
- Cambiar el tipo de un campo (docs/10 §8) sigue fuera de alcance, para
  cualquier entidad — de código o no.
- Revocar la personalización nunca borra ni depreca los campos que ya se
  agregaron con ella habilitada — solo bloquea agregar campos nuevos.

## 5. Verificación sugerida

1. Entrar a `/admin/schema/entities/Account` — debería verse el aviso y
   el botón "Habilitar personalización".
2. Habilitarla, confirmar que redirige al mismo detalle y que ahora
   aparece "Agregar campo" arriba a la derecha.
3. Agregarle un campo de prueba (p. ej. `taxId`, texto, nullable) y
   confirmar que aparece en la tabla de campos de `Account`.
4. Entrar a `/entities/Account` (docs/14, el CRUD de registros) y
   confirmar que el campo nuevo aparece en el formulario de alta/edición
   — es la prueba de que `CompositeEntityMetaProvider` realmente está
   fusionando, no solo mostrándolo en la pantalla de administración.
5. Deshabilitar la personalización, confirmar que "Agregar campo" queda
   bloqueado de nuevo mientras el campo ya agregado sigue viéndose y
   funcionando en el CRUD de registros.
