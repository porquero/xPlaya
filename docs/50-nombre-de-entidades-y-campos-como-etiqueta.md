# 50 · "Nombre" de entidades y campos: etiqueta editable + auto-creación del labelKey base

## Pedido de Cristian (verbatim, en vivo)

> Revisé la administración de entidades y campos, y luego de establecer su
> texto, label o etiqueta, ya no es posible modificarlo. Para poder hacerlo
> se debe crear manualmente el labelKey en entities/Label.
>
> Observé que al crear una entidad con caracteres especiales como "Esta sí"
> (espacio y tilde) no supe como nombrar el labelKey. En este punto pienso
> que debemos usar la normalización que se logró en la creación de campos
> para definir el "Nombre lógico" (field) usando CamelCase. Usar la misma
> lógica en la creación de un campo: Nombre, Nombre lógico, Columna física;
> para una entidad, añadiendo el campo "Nombre" (label).
>
> Además, implementa que al momento de crear una entidad se creen los
> labelKey base, así como en la creación de sus campos.

## Lo que había antes (investigación, corrección de una premisa)

`field_new.html.twig` ya tenía un campo "Nombre del campo" con un script de
normalización (`stripAccents`/`tokens`/`toCamelCase`/`toSnakeCase`) que
autocompletaba "Nombre lógico"/"Columna física" al salir del campo
(`blur`) - eso es real y seguía andando bien. Pero ese `<input>` **no tenía
`name`**, así que su valor nunca viajaba al servidor: se usaba solo como
borrador para escribir los otros dos campos, y se descartaba apenas se
enviaba el formulario. Ni `SchemaSynchronizer::addField()` ni
`createEntity()` tocaban `xplaya_label` en ningún punto.

Esto corrige la premisa del tercer pedido ("así como en la creación de sus
campos"): la creación de un campo **tampoco** creaba un labelKey - lo
parecía, porque el formulario mostraba "Nombre del campo", pero ese texto
se perdía. Este trabajo agrega la capacidad a los dos lados (entidad y
campo) de una, en vez de "replicar" algo que en los hechos no existía
todavía.

## Qué se hizo

### 1. "Nombre" en la creación de una entidad

`entity_new.html.twig` gana un campo "Nombre" arriba de "Nombre lógico"/
"Tabla física", con el mismo script de normalización que ya usaba
`field_new.html.twig` (letra por letra, ver el comentario en ese archivo).
Única diferencia real de comportamiento: acá el nombre lógico de una
entidad se capitaliza siempre entero (`Vendor`, `Account`,
`TaskDefinition`) - "Nombre lógico" se deriva en **PascalCase**
(`toPascalCase()`), no en camelCase como el de un campo. Con "Esta sí"
como Nombre, el autocompletado ahora sugiere `EstaSi`/`esta_si` en vez de
obligar a escribir a mano un nombre lógico con espacio y tilde.

`SchemaCreateEntityPageController` lee el nuevo campo `label` del POST y
se lo pasa a `SchemaSynchronizer::createEntity(..., label: ...)`, un
parámetro opcional nuevo (`?string $label = null` - no rompe ningún
llamador existente, incluida la consola). `xplaya:schema:create-entity`
gana `--label` para el mismo caso desde la terminal.

### 2. Auto-creación del labelKey base

`createEntity()` y `addField()` llaman, al final, a un método **privado**
nuevo: `SchemaSynchronizer::setLabel(string $entityName, ?string
$logicalName, string $label)`. Con `$logicalName = null` escribe el
labelKey de la entidad (`'Vendor'`); con un nombre lógico, el de un campo
(`'Vendor.taxId'`) - exactamente la convención que `Http\Labels` ya
documentaba. Un `$label` vacío o ausente no hace nada: la entidad/campo
sigue resolviendo su nombre para mostrar con el fallback de siempre
(`Http\Labels::humanize()`), sin fila nueva en `xplaya_label`.

Deliberadamente privado, no un método de edición público - ver punto 4.

### 3. Retrofit en la creación de un campo

`field_new.html.twig`: el `<input id="field-label">` ahora sí tiene
`name="label"` y viaja al servidor. `SchemaAddFieldPageController` lo lee
y se lo pasa a `addField(..., label: ...)`. `xplaya:schema:add-field`
gana `--label` para consola, mismo criterio que el comando de entidad.

### 4. El gap original: editar una etiqueta ya puesta - REVERTIDO tras corrección de Cristian

La primera entrega de este trabajo agregó edición de etiqueta directo en
las pantallas de administración de esquema: un `<input>` en
`field_edit.html.twig` (reemplazando la fila estática "Etiqueta:") y un
mini-formulario nuevo en `entity_detail.html.twig`, cada uno con su propio
guardado llamando a `setLabel()`.

Cristian lo corrigió en vivo, viendo `/admin/schema/entities/{entity}`:

> Veo que agregaste el campo label en la administración de la entidad
> (ejemplo: /admin/schema/entities/EstaEsUnaEntidadNueva). No debe ir ahí,
> debe crearse un labelkey en la entidad Label.
>
> Todo lo relacionado a etiquetas label debe quedar centralizado en la
> entidad Label.

Revertido de una: el `<input>` de `field_edit.html.twig` volvió a ser la
fila estática "Etiqueta:" de solo lectura; el mini-formulario y su
controlador (`SchemaSetEntityLabelController`) se sacaron enteros -
archivo movido a `_to_delete/` (no se puede `rm` sin permiso explícito en
este entorno) y su entrada en `services.yaml` borrada. `setLabel()` volvió
a ser **privado**: sigue existiendo, pero solo como el paso interno que
`createEntity()`/`addField()` usan para sembrar la base al crear - ninguna
pantalla de administración de esquema ofrece, de acá en más, una forma
paralela de editar una etiqueta ya puesta. Modificarla es, exclusivamente,
trabajo del CRUD genérico de `entities/Label` - como cualquier otro dato
administrado por esa entidad.

Sí se mantiene sin cambios el punto 1-3 de este documento (el "Nombre" en
la CREACIÓN de una entidad/campo, y la siembra automática del labelKey
base al crear): eso es lo que Cristian pidió explícitamente, y crear una
entidad/campo nueva no es "administrar una ya existente" - es un paso
distinto, en una pantalla distinta (`entity_new.html.twig`/
`field_new.html.twig`, no `entity_detail.html.twig`/`field_edit.html.twig`).

`setLabel()` sigue usando `upsert()` (no un INSERT liso) aunque ahora solo
se llame una vez, al crear: un labelKey recién sembrado puede coincidir
con uno soft-deleted (o incluso activo) cargado a mano desde Label antes
de que la entidad/campo existiera - sembrar la base debe actualizar esa
fila, nunca chocar ni duplicarla. Un `$label` vacío u omitido tampoco toca
nada, por el mismo motivo: no pisar una fila que ya exista con esa clave.

### 5. Arquitectura: `LabelAdminGatewayInterface` nuevo

`LabelGatewayInterface` (lectura, `findAll()`, cacheada per-request) queda
intacta a propósito - es lo que usan `LabelResolver` y los fakes de
`LabelResolverTest`/`EntityFormFieldsTest`/`MenuBuilderTest`, y agregarle
un método de escritura hubiera obligado a tocar los tres sin necesidad.
En su lugar, un puerto separado (mismo patrón que
`DefaultRolePermissionGatewayInterface` separado del lado de lectura de
permisos):

```php
interface LabelAdminGatewayInterface
{
    public function upsert(string $id, string $labelKey, string $locale, string $label): void;
}
```

`PdoLabelGateway` implementa los dos. `upsert()` es `INSERT ... ON
DUPLICATE KEY UPDATE` - `uq_label_key_locale` (database/schema.sql
sección 8) no incluye `deleted` en su UNIQUE KEY, así que un INSERT liso
chocaría contra una fila soft-deleted con la misma clave+locale en vez de
revivirla (mismo patrón ya usado en `RolePermissionAdminGateway`). Sin
tabla ni columna nueva - `xplaya_label` ya tenía la forma correcta desde
el trabajo de labels (docs/37); **no hace falta ningún `ALTER TABLE`**.

`SchemaSynchronizer` recibe `LabelAdminGatewayInterface $labels` (autowired
por tipo) y `string $defaultLocale` (bindeado a
`%xplaya_core.default_locale%` en `services.yaml`, mismo patrón que
`Http\LocaleContext`). Siempre el locale default de la INSTANCIA, nunca el
de sesión del actor: `Admin` no puede importar `Http\LocaleContext`
(regla 13) - un locale distinto se sigue cargando a mano desde
`entities/Label`, único lugar (ver punto 4) donde una etiqueta ya puesta
se administra.

### 6. Estandarización: también un label PLURAL, en los dos lados (B029)

Corrección en vivo de Cristian sobre esta misma entrega, después de
confirmar el punto 1-3 (verbatim: "estandariza: Creación de entidad: Crea
label singular (ya implementado) y también label plural. Creación de
campo de entidad: Crea label singular y también label plural"). Extiende,
sin tocar el diseño de fondo, el mismo mecanismo del punto 2 a un segundo
labelKey:

- `entity_new.html.twig` suma un campo "Nombre en plural" (`name=
  "labelPlural"`, opcional) entre "Nombre" y "Nombre lógico". Su
  autocompletado es deliberadamente ingenuo: al salir de "Nombre", si
  "Nombre en plural" está vacío, sugiere `Nombre + "s"` - un punto de
  partida editable, no una regla gramatical (`Proveedor` sugiere
  `Proveedors`, no el correcto `Proveedores`); el usuario lo corrige a
  mano antes de enviar, mismo criterio de "solo pisa si está vacío" que ya
  usan "Nombre lógico"/"Tabla física".
- `field_new.html.twig` suma el mismo campo ("Nombre del campo en
  plural", `name="labelPlural"`) con idéntico criterio de autocompletado.
- `SchemaSynchronizer::createEntity()`/`addField()` ganan un parámetro
  opcional más, `?string $labelPlural = null`, y llaman a `setLabel(...,
  plural: true)` - mismo método privado del punto 2, ahora con un tercer
  parámetro `bool $plural = false` que agrega el sufijo `.plural` a la
  clave calculada (`'Vendor.plural'` para una entidad, `'Vendor.
  taxId.plural'` para un campo). Un `$labelPlural` vacío u omitido no
  hace nada, igual que el singular.
- `SchemaCreateEntityPageController`/`SchemaAddFieldPageController` leen
  `labelPlural` del POST y lo pasan igual que `label`.
  `xplaya:schema:create-entity`/`xplaya:schema:add-field` ganan
  `--label-plural` para el mismo caso desde la terminal.
- **Deliberadamente no se agrega** ningún `Http\Labels::fieldPlural()`:
  nada en el motor consume todavía el plural de un CAMPO (el de una
  ENTIDAD sí lo resuelve `Http\Labels::entityPlural()`, que ya existía
  antes de este trabajo). Este punto solo siembra la fila en
  `xplaya_label` para cuando haga falta un consumidor real - mismo
  espíritu que otras piezas "dormidas" del motor, sin inventar una
  pantalla que las exponga antes de tiempo.
- Tests nuevos en `SchemaSynchronizerTest`: siembra del plural de entidad
  y de campo cuando se pasa, ausencia de fila cuando se omite, y que pasar
  solo el plural no siembra (ni pisa) el singular.

### 7. `name`/`detail`: los dos campos implícitos también nacen con su labelKey

Pedido en vivo de Cristian, después del punto 6: "Agregar por defecto en
la entidad Label los labelkey, de una entidad que se crea, los campos
name y detail". Un gap real que quedaba desde el punto 2: `name`/`detail`
son los dos campos de negocio que `createEntity()` provisiona el mismo
(ver el comentario en el propio método) sin que ningún formulario los
pida - a diferencia de un campo agregado con `addField()`, que sí tiene
su propio "Nombre"/"Nombre en plural" en `field_new.html.twig`. Sin
labelKey propio, los dos se mostraban con el fallback `humanize()`
(`Http\Labels::field()`) - en inglés (`'Name'`/`'Detail'`), porque el
nombre lógico del campo lo es, hasta que un administrador creara la fila
a mano desde `entities/Label`. Exactamente el mismo problema que este
trabajo (B029) vino a evitar para la entidad misma, sin cerrarlo todavía
para estos dos campos.

`createEntity()` ahora siembra los dos, siempre, con texto fijo en
español, justo después de provisionarlos:

```php
$this->setLabel($name, 'name', 'Nombre');
$this->setLabel($name, 'detail', 'Detalle');
```

Mismo `setLabel()`/`upsert()` de siempre - no depende de si se pasó
"Nombre"/"Nombre en plural" para la entidad, y una fila cargada a mano
para `'Vendor.name'` antes de crear la entidad se actualiza, nunca se
duplica. Texto fijo a propósito, no configurable desde
`entity_new.html.twig`: son dos campos de sistema con nombre lógico fijo
(`name`/`detail`), no algo que el formulario de creación pida - el punto
de entrada para cambiarlos a otra palabra (`"Descripción"` en vez de
`"Detalle"`, por ejemplo, según el rubro del cliente - ver el ejemplo en
el docblock de `LabelDefinition`) sigue siendo, como cualquier otro
labelKey, editar la fila desde `entities/Label` después de creada la
entidad.

Tests nuevos en `SchemaSynchronizerTest`: siembra de `'Vendor.name'` =
`'Nombre'` y `'Vendor.detail'` = `'Detalle'` al crear, sin depender de
ningún otro parámetro; y que una fila preexistente para `'Vendor.name'`
se actualiza en vez de duplicarse (mismo patrón que el labelKey base).

## Qué falta para probarlo

- Crear una entidad con "Nombre" = `Esta sí` y confirmar que "Nombre
  lógico"/"Tabla física" se autocompletan a `EstaSi`/`esta_si`, y que el
  detalle de la entidad muestra "Esta sí" (sin tener que crear nada a mano
  en `entities/Label`).
- Crear un campo con "Nombre del campo" = `Dirección de correo` y
  confirmar que aparece como tal en el listado/detalle de la entidad, sin
  pasar por `entities/Label`.
- Confirmar que `field_edit.html.twig` volvió a mostrar "Etiqueta:" de
  solo lectura (sin `<input>`), y que `/admin/schema/entities/{entity}` no
  tiene ningún formulario de "Nombre" - cambiar cualquiera de las dos
  etiquetas se hace exclusivamente desde `entities/Label`.
- Crear una entidad con "Nombre" = `Proveedor` y confirmar que "Nombre en
  plural" se auto-sugiere como `Proveedors` al salir del campo (punto de
  partida ingenuo, editable) - corregirlo a mano a `Proveedores` antes de
  enviar y confirmar que `entities/Label` termina con dos filas:
  `Vendor` = "Proveedor" y `Vendor.plural` = "Proveedores".
- Mismo chequeo para un campo: "Nombre del campo" = `Dirección de correo`,
  "Nombre del campo en plural" sugerido como `Dirección de correos`,
  corregido a mano a `Direcciones de correo`, y confirmar en
  `entities/Label` la fila `Vendor.direccionDeCorreo.plural` (o el nombre
  lógico que corresponda).
- Crear una entidad nueva y confirmar en `entities/Label` dos filas
  nuevas sin haber tocado nada más: `Vendor.name` = "Nombre" y
  `Vendor.detail` = "Detalle" - y que el listado/detalle de la entidad ya
  muestra esas columnas en español, no en inglés.
- `phpunit`/`deptrac` reales (no corren en este entorno) - tests nuevos en
  `SchemaSynchronizerTest`.
