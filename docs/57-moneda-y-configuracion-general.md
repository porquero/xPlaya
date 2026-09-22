# 57 · Módulo de monedas + Configuración general del sistema (B036)

Pedido de Cristian, verbatim: "Continúa con B036. En este caso considera
un módulo para definir la moneda base y añadir otras monedas y valor de
conversión en relación a la moneda base. Pienso en usar el manejo de
entidades para añadir monedas e iniciar con la vista de configuración
general del sistema para establecer valores globales, como en este caso
la moneda base. Otros como lenguaje, número de decimales a mostrar,
formato de moneda, zona horaria, separador de decimales y miles, formato
de fecha a mostrar, entre otros se irán agregando en el futuro".

## El problema, y qué queda deliberadamente afuera

El texto original de B036 en el backlog habla de un "Campo tipo Moneda"
que convierte al cambiar de tipo/moneda - eso es una FASE POSTERIOR (un
`FieldType::Currency` real, con conversión por registro) que esta entrega
NO implementa. Lo que Cristian pidió ahora, en cambio, es la base sin la
cual esa fase futura no tiene sentido: un catálogo de monedas con su tasa
de conversión, y un lugar donde el sistema sepa cuál de ellas es la
"base". Todo lo demás (el campo de tipo Moneda en sí, resolver la
conversión al mostrar/guardar un valor) queda para cuando se pida
explícitamente.

## Diseño: Moneda como entidad del Entity Manager, no código nuevo

"Usar el manejo de entidades para añadir monedas" se tomó al pie de la
letra: `Moneda` nace sembrada DIRECTO en SQL (`database/schema.sql`,
sección 5d), con la MISMA forma exacta que
`Admin\SchemaSynchronizer::createEntity()` habría dejado si un
administrador la hubiera creado desde `/admin/schema` - mismo criterio
que la conversión de Account/Contact a entidades de base en la sección 5c
(ver el propio comentario de esa sección). Cero clase `*Definition`
escrita a mano, cero cambio en `Schema/DbEntityMetaProvider` ni en ningún
otro código del motor: `is_custom = 1` en `xplaya_entity_type` (a
diferencia de Account/Contact/Task, que quedan en `0` por ser del set fijo
original), porque así es exactamente como
`SchemaGateway::insertEntityTypeCatalogRow()` marca una entidad creada por
el Entity Manager - Moneda es una en todo sentido, simplemente ya viene
puesta de fábrica.

Campos, además de `name`/`detail` (que todo `createEntity()` siembra
siempre):

- `codigo`: código ISO 4217 u otro identificador corto ("CLP", "USD").
- `tasaConversion` (`DECIMAL(14,2)`): cuántas unidades de la MONEDA BASE
  equivalen a 1 unidad de ESTA moneda. Para la moneda que hoy es la base,
  el valor de referencia es `1.00` - nada en el motor lo fuerza (regla 8,
  sin CHECK/trigger), es una convención que el administrador mantiene a
  mano.

`supports_own_scope = 0`, `supports_team_scope = 0`: un catálogo de
referencia compartido, no un registro de negocio con dueño/equipo - mismo
criterio que `Label` (`Schema/Definition/LabelDefinition::
supportsOwnScope()`/`supportsTeamScope()`, las dos `false`).

Administrar los REGISTROS de Moneda (alta/edición/borrado, elegir su
`codigo`/`tasaConversion`) no tiene pantalla propia: es el CRUD genérico
de siempre, `/entities/Moneda` - ninguna pantalla bespoke, tal como lo
pidió Cristian.

### Por qué el orden de los campos necesitó un ajuste

`SchemaGateway::findReadyFields()` ordena
`ORDER BY created_at ASC, id ASC`, y `listFields[0]` (el primer campo del
layout) es la convención de "etiqueta de un registro" que ya usan
`CompositeEntityMetaProvider::relationLabels()`,
`EntityCreatePageController`/`EntityEditPageController::
enumSourceOptions()`, `EntityDetailPageController::enumSourceLabels()` y
`EntityPickerSearchController` (ver también docs/56, sección "Atención:
listFields[0] se reusa..."). Sembrar las cuatro filas de
`xplaya_field_definition` con el mismo `NOW()` habría dejado el
desempate en manos del `id` (alfabético: `codigo`, `detail`, `name`,
`tasa`), y `name` habría dejado de ser `listFields[0]` - la etiqueta de
una Moneda en cualquier desplegable habría sido, sin que nadie lo haya
decidido, `codigo` en vez de `name`. Se corrigió escalonando
`created_at` un segundo por fila (`name`, `detail`, `codigo`,
`tasaConversion`, en ese orden) - el mismo efecto que si un administrador
hubiera creado estos cuatro campos uno detrás del otro desde
`/admin/schema`.

## Diseño: "Configuración general del sistema" (`/admin/settings`)

Una tabla nueva e independiente, `xplaya_system_setting`, de UNA sola
fila (`id` fijo en 1 - este proyecto no es multi-tenant). Deliberadamente
por FUERA de `xplaya_entity_definition`: esto no es una entidad, no tiene
ACL propia, no aparece en `/admin/schema` - el único gate es
`#[IsGranted('ROLE_ADMIN')]` en `SystemSettingsPageController`, igual que
`/admin/menu` o `/admin/permissions`.

Hoy tiene una sola columna, `base_currency_id` (una referencia SIN FK,
regla 8, a `xplaya_moneda.id` - `NULL` es un estado válido, "todavía no
se configuró ninguna", y `PdoSystemSettingGateway::findBaseCurrencyId()`
nunca inventa un default). Los demás valores que Cristian mencionó para
más adelante - idioma, cantidad de decimales, formato de moneda, zona
horaria, separador de miles/decimales, formato de fecha - se suman como
columnas nuevas de a una, cada una con su propio `ALTER TABLE` (regla
15) cuando se implementen, NUNCA como un blob JSON genérico: mismo
criterio que el resto del motor (`FieldDefinition`, `DetailLayout`) de
columnas tipadas explícitas en vez de una bolsa de claves/valores sin
forma.

No se valida que `base_currency_id` corresponda a una fila real de
Moneda - mismo criterio que `Contact.accountId`, nunca validado contra
`Account` tampoco (regla 8). El `<select>` de la pantalla solo ofrece ids
reales, así que en la práctica esto no pasa; una referencia colgada por
un borrado externo directo a la base queda, a propósito, como caso
límite no manejado.

### Capas: gateway propio, más un facade delgado

`Access/Contract/SystemSettingGatewayInterface` (`findBaseCurrencyId()`/
`saveBaseCurrencyId()`) + `Infrastructure/Persistence/
PdoSystemSettingGateway` - PDO plano, mismo motivo que
`RolePermissionAdminGateway`: ninguna otra cosa puede escribir esta
tabla, así que va directo a `ConnectionIsolationPass::ALLOWED` con esa
justificación (no es un ciclo de bootstrapping de `EntityMeta` como
`PdoLayoutGateway`/`SchemaGateway` - es, simplemente, una tabla de
administración sin ACL, igual que `RolePermissionAdminGateway`/
`PdoMenuGateway`).

Por encima, `Admin\SystemSettingsAdministrator` - un facade delgado, cero
imports de Symfony (regla 13), mismo molde que
`PermissionAdministrator`/`MenuAdministrator`/`SchemaSynchronizer`. Se
consideró saltearlo (`MenuAdminReorderController` ya inyecta
`MenuGatewayInterface` directo, sin facade, precisamente porque
`setVisible()`/`reorder()` son "gateway puro, sin ninguna validación de
negocio que mover" - ver el docblock de `MenuAdministrator`), pero acá se
optó por el facade desde el primer valor global: este módulo va a CRECER
(cada valor nuevo puede llegar con su propia validación - un formato de
fecha inválido, una zona horaria desconocida) y tenerlo desde ahora evita
que el día de mañana una validación nueva quede repartida entre el
controlador y el gateway.

`SystemSettingsPageController` (GET+POST, un solo controlador, form
plano + redirect a sí mismo - mismo criterio que
`SchemaFieldEnumValuesPageController`/`SchemaEntityLayoutListPageController`,
sin JSON porque no hay nada rico que perder entre POSTs) resuelve el
`<select>` de monedas con el MISMO patrón que
`EntityCreatePageController::enumSourceOptions()` (B034): hasta 200
registros de Moneda vía `DataAccess::list()`, ordenados por su propio
`listFields[0]`, value=id/label=ese campo. Un actor sin Read sobre Moneda
ve el desplegable vacío en vez de que la pantalla explote.

## Migración de datos

El SQL exacto está en
`database/migraciones/57-moneda-y-configuracion-general.sql` (regla 15);
`database/schema.sql` ya refleja la forma final para una instalación
nueva, incluyendo un valor por defecto (Peso Chileno, `CLP`, como moneda
base) para que una instalación nueva arranque funcional en vez de vacía.

**Punto para marcar explícitamente**: no quedó claro en ningún lado si
`database/seed_demo.sql` corre también sobre una instalación real (el
propio archivo se llama "demo", pero el bloque de `xplaya_menu_item` que
ya tenía dice migrar 1:1 el menú que `_app_layout.html.twig` traía escrito
a mano - o sea, algo que suena a base, no a demo). Para no apostar a una
sola respuesta, los datos por defecto de este cambio (la fila de Peso
Chileno, la fila de `xplaya_system_setting`, el ítem de menú
"Configuración general") se duplicaron en LOS TRES lugares:
`schema.sql`, `seed_demo.sql` Y la migración `57-...sql` - vale la pena
que confirmes, cuando puedas, si `seed_demo.sql` corre en tu base real o
no, para eventualmente resolver esta ambigüedad de una vez por todas en
vez de seguir duplicando cada vez que aparece un caso así (ya pasó antes
con B040).

## Deliberadamente fuera de esta primera versión

- El propio `FieldType::Currency` del texto original de B036 (un campo
  que convierte de moneda al cambiar de tipo/valor) - esta entrega es
  solo la base (catálogo + moneda base), sin la cual ese campo no tendría
  contra qué convertir.
- Validar `base_currency_id` contra una fila real de Moneda (regla 8, ver
  arriba).
- Cualquier otro valor global mencionado por Cristian (idioma, decimales,
  formato de moneda, zona horaria, separadores, formato de fecha) - cada
  uno se suma cuando se pida, con su propia columna y su propia fila de
  formulario en `/admin/settings`.
- Elegir a mano qué campo de Moneda se usa como etiqueta (hoy siempre
  `listFields[0]`, es decir `name` - ver la sección de arriba sobre el
  orden de campos), igual que el resto del motor (docs/55/56).

## Falta para probarlo

- Aplicar `database/migraciones/57-moneda-y-configuracion-general.sql` en
  tu base real (si tu instalación SÍ corre `seed_demo.sql` sobre datos
  reales, esto va a fallar por duplicado - correr solo lo que falte).
- `phpunit`/`deptrac` reales.
- En el navegador: entrar a `/entities/Moneda`, confirmar que el CRUD
  genérico funciona (alta, edición, que "Peso Chileno" ya aparece
  sembrado); entrar a "Configuración general" (nueva entrada del menú
  Administración) y confirmar que el desplegable de moneda base lista las
  monedas cargadas, que guardar un cambio persiste y vuelve a mostrar el
  valor elegido, y que la etiqueta de cada opción es el NOMBRE de la
  moneda (no el código) - confirmando que el ajuste de orden de campos
  funcionó.
