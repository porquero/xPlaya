# 59 · Moneda: "código" como campo etiqueta de la vista lista (B036, ajuste)

Pedido de Cristian, verbatim: "Cambia el listado del campo moneda y usa el
código para mostrar en las opciones".

## Qué pide esto en realidad

`Moneda` nació (docs/57) con `listFields` por defecto — el conjunto fijo
que `Schema\DbEntityMetaProvider::toMeta()` arma para toda entidad del
Entity Manager sin configuración propia: TODOS sus campos no deprecados,
en el orden en que se crearon (`name`, `detail`, `codigo`,
`tasaConversion` — ver el `created_at` escalonado a propósito que docs/57
ya explica). Eso puso `name` (el nombre largo, "Peso Chileno", "Dólar
estadounidense") como `listFields[0]`.

Desde B040 (docs/56), `listFields[0]` no es solo la primera columna de la
vista lista de `/entities/Moneda` — es la convención que TODO el motor usa
como "campo que representa un registro" en cualquier lugar que necesite
una etiqueta corta:

- El selector de moneda de un "Campo tipo Moneda" (B036, docs/58) — un
  `<select>` de tipo B034, `enumSourceOptions()`.
- El `<select>` de moneda base en "Configuración general" (docs/57),
  mismo mecanismo.
- `EntityDetailPageController::enumSourceLabels()` — la etiqueta que se
  muestra en modo vista para un valor ya guardado.
- Cualquier relación `BelongsTo` futura hacia `Moneda`
  (`CompositeEntityMetaProvider::relationLabels()`).

Con `name` primero, esos `<select>` mostraban "Peso Chileno", "Dólar
estadounidense" — nombres largos, poco escaneables cuando lo que importa
es distinguir rápido entre monedas. Cristian pidió lo contrario: que
esas opciones muestren el código corto ("CLP", "USD").

## Implementación: una fila en `xplaya_entity_list_layout`, no código nuevo

B040 ya construyó exactamente el mecanismo que hace falta —
`Admin\SchemaSynchronizer::setListColumns($entityName, array $columns)` —
así que este ajuste es puro dato, cero cambio de código. Guarda:

```
setListColumns('Moneda', ['codigo', 'name', 'tasaConversion'])
```

- `codigo` primero: pasa a ser `listFields[0]`, la etiqueta usada en todo
  el motor (ver arriba).
- `name` se mantiene en la lista, en segundo lugar — sigue siendo útil
  ver el nombre completo en la vista lista de `/entities/Moneda`, solo
  dejó de ser lo primero.
- `tasaConversion` se mantiene también — ya estaba en el conjunto por
  defecto y es información relevante en la grilla de Moneda.
- `detail` (el campo de texto libre que todo `createEntity()` siembra)
  queda AFUERA — mismo criterio que `Schema\Definition\AccountDefinition`
  excluye su propio campo de texto libre (`description`) de
  `listFields` aunque lo mantenga en `detailFields`: un texto largo no
  sirve como columna de grilla ni como etiqueta corta.

No hay comando de consola para `setListColumns()` (no existe, B040 lo deja
solo en `/admin/schema/entities/{entity}/layout/list`) ni acceso directo a
tu base real desde acá, así que el cambio se aplicó como el mismo tipo de
dato-de-instalación que ya tienen los demás valores de fábrica de Moneda
(el propio catálogo, "Peso Chileno" como moneda base): una fila en
`database/schema.sql` (instalación nueva), la misma fila duplicada en
`database/seed_demo.sql`, y el `INSERT ... ON DUPLICATE KEY UPDATE` exacto
en `database/migraciones/59-moneda-listado-usa-codigo.sql` para una base
ya existente — regla 15, aunque esto no sea un `ALTER TABLE`: sigue siendo
el mismo principio (el SQL que trae una base real al día vive en su propio
archivo, nunca solo "aplicado a mano").

## Efecto colateral esperado, no un bug

Como docs/56 ya advertía en su propia sección "`listFields[0]` se reusa
como 'campo etiqueta' en otros lados": este cambio no es puramente
cosmético en la vista lista de Moneda — cambia, a la vez, qué texto
representa a una Moneda en CUALQUIER otro lugar del sistema que hoy
resuelva esa etiqueta (los tres puntos listados arriba). Es exactamente el
efecto que Cristian pidió ("usa el código para mostrar en las opciones"),
documentado acá para que quede claro que es intencional, no una
sorpresa.

## Deliberadamente fuera de esta versión

- Un "campo etiqueta" independiente del orden de `listFields` (B040 ya lo
  dejó fuera de su propio alcance — ver docs/56) — seguiría siendo
  necesario si algún día se quisiera, por ejemplo, código en las opciones
  pero nombre completo en la vista lista; hoy los dos usos comparten
  forzosamente el mismo campo.
- Ningún cambio de código: `SchemaSynchronizer::setListColumns()`,
  `Http\EntityFormFields`, `EntityDetailPageController` y las plantillas
  ya sabían hacer esto desde B040/B034 — este ajuste es 100% dato.

## Falta para probarlo

- Aplicar `database/migraciones/59-moneda-listado-usa-codigo.sql` en tu
  base real (`database/schema.sql`/`seed_demo.sql` ya reflejan la forma
  final para una instalación nueva).
- En el navegador: `/entities/Moneda` muestra "Código" como primera
  columna de la grilla; el selector de moneda de un campo "Campo tipo
  Moneda" (docs/58) y el `<select>` de moneda base en "Configuración
  general" (docs/57) muestran el código ("CLP", "USD") en cada opción en
  vez del nombre completo.
