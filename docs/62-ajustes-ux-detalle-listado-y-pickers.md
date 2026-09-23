# 62 · Cuatro ajustes UX: relacion en detalle, listado clickeable, loader en pickers (ajuste)

Pedido de Cristian, verbatim, cuatro puntos en un mismo mensaje:

- "En la vista detalle en SimulacionCredito el 'Cliente id' se ve como ID,
  debe verse su dato (name)."
- "En la vista detalle en la columna Moneda el dato se ve 'moneda-clp',
  debe verse el codigo."
- "En el listado, los campos tipo Link deben ser clickeables tambien."
- "Agregar un loader en los modals que se usan para seleccionar registros
  foraneos o relacionados. Ejemplos: En 'Seleccionar registros
  relacionados', en #teams-modal, en #assign-modal, Al seleccionar
  registro relacionado padre."

## Punto 1: relacion BelongsTo sin resolver en el detalle - corregido

`EntityDetailPageController` sabia resolver un catalogo estatico
(`enumLabels()`, B007) y un campo Lista con entidad fuente
(`enumSourceLabels()`, B034), pero nunca una relacion `BelongsTo` de
verdad (`Access\Meta\RelationDefinition`) - a diferencia de
`EntityCreatePageController`/`EntityEditPageController`, que SI tienen su
propio `relationLabels()` para resolver el picker de una relacion asi. Sin
ese metodo, `entity/detail.html.twig` no tenia ninguna rama que capturara
este caso en su cadena de `elseif` de renderizado de celda, y caia
derecho al `{{ value }}` final - el id crudo del registro relacionado
("Cliente id" mostrando el id de `Account`/`Contact` en vez de su nombre).

**Correccion**: se agrego `EntityDetailPageController::relationLabels()`,
mismo patron casi al caracter que el de
`EntityCreatePageController`/`EntityEditPageController` - un `find()` por
relacion `BelongsTo` con valor cargado en `$row`, etiqueta = primer campo
de listado del destino (`$targetMeta->layout->listFields[0]`, el mismo
campo que ya usan `relatedSections()`/`enumSourceLabels()`). Se pasa como
variable de plantilla nueva (`relationLabels`), separada de `enumLabels` -
los dos mecanismos son mutuamente excluyentes por campo (un campo nunca es
Enum-con-fuente Y relacion BelongsTo a la vez), asi que no hay ninguna
clave que se puedan pisar entre si. `entity/detail.html.twig` gano una
rama nueva (`relationLabels[cell.name] is defined`) justo antes del
`{{ value }}` final, despues de la de `enumLabels`.

Un valor que no se resuelve (relacion sin valor cargado, actor sin Read
sobre el destino, o fila destino borrada despues) simplemente no entra al
mapa - la plantilla cae al id crudo, exactamente igual que antes de que
este metodo existiera, nunca a un texto inventado. Mismo criterio "revelar
lo minimo" que ya usa el resto del motor.

## Punto 2: columna Moneda mostrando el id crudo - investigado, SIN corregir

A diferencia del punto 1, aca el mecanismo que deberia resolver esto YA
EXISTE y, leido con cuidado, deberia funcionar: el campo Moneda de un
bundle de moneda (`Admin\SchemaSynchronizer::addCurrencyField()`) es un
`Enum` con `enumSourceEntity = 'Moneda'` (B034), y
`EntityDetailPageController::enumSourceLabels()` ya hace exactamente el
mismo `find()` + resolucion de etiqueta que el punto 1 - y esta se pasa a
la plantilla desde antes de esta sesion (`enumLabels[cell.name][value] is
defined`).

Se revisaron, sin encontrar ningun bug de codigo, los tres lugares donde
esto se podria estar rompiendo:

- **Permisos de campo**: `FieldSecurity` hereda todos los campos de la
  entidad por defecto (una restriccion es la EXCEPCION, no la regla) - un
  rol con acceso `read`/`all` a `Moneda` (como `role-admin`, sembrado por
  `database/migraciones/57-moneda-y-configuracion-general.sql`) deberia
  poder leer `codigo` sin ninguna fila adicional en
  `xplaya_role_permission_field`.
- **`listFields[0]` de Moneda**: `docs/59`/`database/migraciones/59-moneda-listado-usa-codigo.sql`
  ya deja `codigo` primero en `xplaya_entity_list_layout` para `Moneda` -
  pero ESTADO.md marca ese punto como "Aplicado, sin commitear" con una
  nota pendiente ("Requiere INSERT manual en tu base real... Falta que
  confirmes en el navegador") que nunca quedo tachada como confirmada. Si
  ese INSERT nunca se corrio contra la base real, `listFields[0]` de
  `Moneda` hoy caeria al orden de creacion de campo (`name` primero,
  segun el propio seed) - lo que mostraria "Peso Chileno", NO el id crudo
  "moneda-clp" que Cristian reporta.
- **El propio id "moneda-clp"**: es literalmente el id que
  `database/migraciones/57-moneda-y-configuracion-general.sql` le dio a la
  fila semilla del Peso Chileno - no un id generado al azar. Que
  `enumSourceLabels()` devuelva justo ESE valor sin resolver (en vez de,
  por ejemplo, "Peso Chileno" si `listFields[0]` fuera `name`) apunta a que
  el `find('Moneda', 'moneda-clp', $actor)` mismo esta devolviendo `null`
  para este actor/registro en particular - no a un problema de que campo
  usar como etiqueta.

No se toco ningun codigo para este punto: sin acceso a la base de datos
real ni al navegador desde este entorno (el bridge a la maquina de
Cristian no llega a MariaDB en `127.0.0.1:3306` - un servicio en el propio
localhost del otro lado no es alcanzable desde aca), no hay forma de
distinguir, sin que Cristian confirme un dato mas, entre estas dos
hipotesis:

1. La fila `moneda-clp` fue borrada/reemplazada en algun momento (una
   moneda de prueba que se elimino y no quedo ningun registro apuntando a
   una vigente) - un problema de DATOS, no de codigo.
2. `docs/59`/migracion 59 nunca se aplico de verdad contra la base real -
   un problema de que a Cristian le falta correr ese `.sql` (o el
   `setListColumns()` que documenta ESTADO.md nunca se ejecuto realmente).

**Lo que hace falta para saber cual es**: abrir `/entities/Moneda` en el
navegador y mirar la primera columna de la tabla - si dice "Código" (con
"CLP" debajo) la migracion 59 SI esta aplicada y el problema es la
hipotesis 1 (dato huerfano); si dice "Nombre" (con "Peso Chileno" debajo),
falta aplicar `database/migraciones/59-moneda-listado-usa-codigo.sql`
contra la base real.

## Punto 3: campos tipo Link (Web) no clickeables en el listado - corregido

`entity/detail.html.twig` ya pintaba un campo `String` con
`FieldFormat::Url`/`phone`/`email` como link clickeable desde antes de
esta sesion (via `fieldFormats()`) - `entity/list.html.twig` nunca tuvo el
equivalente: ni recibia `fieldFormats` desde
`EntityListPageController`, ni su cadena de `elseif` de celda tenia
ninguna rama para eso, asi que un campo Link en el listado siempre caia al
texto plano.

**Correccion**: `EntityListPageController` gano su propio `fieldFormats()`
- mismo metodo, casi al caracter, que el de `EntityDetailPageController`
(duplicado a proposito, mismo criterio que `relationLabels()` entre
`EntityCreatePageController`/`EntityEditPageController`) - pasado a la
plantilla como variable nueva. `entity/list.html.twig` gano las mismas
tres ramas (`tel:`/`mailto:`/`http(s)`, este ultimo con
`target="_blank" rel="noopener"`) que `entity/detail.html.twig` ya tenia,
en la cadena de la columna NO-primera (la primera columna siempre es el
link al detalle del registro - nunca tiene sentido que ademas sea un Link
externo, ninguna entidad del motor pone su campo identificador en formato
Web).

## Punto 4: loader en los modals de seleccion de registros - corregido

Los cuatro ejemplos que dio Cristian ("Seleccionar registros
relacionados", `#teams-modal`, `#assign-modal`, el picker BelongsTo de
`entity/_form_fields.html.twig`) comparten un unico componente JS
(`.relation-picker-search`/`.relation-picker-results`, `runSearch()` en
`app.js`) - un solo cambio ahi alcanza para los cuatro.

**Correccion**: `runSearch()` ahora pinta una fila de "Buscando..." (con
un `spinner-border` de Tabler/Bootstrap) en `resultsEl` ANTES de lanzar el
`fetch()`, no despues. `renderResults()` (cuando la respuesta llega bien)
y el `.catch()` de error (cuando falla) ya empezaban los dos con
`resultsEl.innerHTML = ''` - eso solo, sin ningun cambio adicional, ya
alcanza para que la fila de carga desaparezca sola apenas la respuesta
llega, sea cual sea el resultado.

## Ajuste posterior: el punto 3 era la punta de un problema general

Cristian, verbatim, tras ver el punto 3 arriba: "Sigue el error al
mostrar registro en las vistas de listas. Ocurre para campos de entidades
foraneas y para campos tipo lista. Otro ejemplo: En la entidad Cliente, el
campo origen en la vista detalle se ve el texto 'Campaña digital' pero en
la lista se ve el dato 'campana_digital'. Al parecer es un problema
general."

Tenia razon: el punto 3 (Links) solo tapaba una de las tres resoluciones
de etiqueta que le faltaban al listado. `entity/list.html.twig` NUNCA
paso, en ningun momento, por ninguna de las tres que
`entity/detail.html.twig` ya tenia desde antes de esta sesion -
`enumLabels()` (B007, catalogo estatico), `enumSourceLabels()` (B034,
campo Lista con entidad fuente) ni `relationLabels()` (relacion
`BelongsTo`, agregado recien en el punto 1 de este mismo documento). El
listado mostraba SIEMPRE el valor crudo guardado (el valor de catalogo
como `campana_digital`, o el id de la fila relacionada) para cualquiera de
los tres tipos de campo - el ejemplo de "origen" ("Campaña digital") es
B007; "Cliente"/relacion es lo mismo que el punto 1 pero en el listado en
vez del detalle.

**Correccion**: `EntityListPageController` gano sus propios `enumLabels()`
(identico al de `EntityDetailPageController`, sin I/O), `enumSourceLabels()`
y `relationLabels()` - los dos ultimos con una diferencia importante frente
a sus gemelos del detalle: el detalle resuelve UNA fila (un `find()` por
campo con valor), pero el listado puede traer hasta `MAX_LIMIT` (200) filas
a la vez - resolver celda por celda hubiera sido un `find()` por CELDA.
`QueryCriteria::$filters` solo hace igualdad simple (ver su propio
docblock, "Phase 1") - no hay forma de pedirle a `DataAccess::find()`/`list()`
"traeme estos N ids de un saque" -, asi que en su lugar se junta el
conjunto de valores UNICOS que aparecen en TODAS las filas para cada
campo, y se resuelve cada valor distinto una sola vez. El costo real queda
acotado a un `find()` por (campo, valor distinto) - nunca por (campo,
fila) -, y en la practica bastante menos: varias filas suelen compartir el
mismo origen/cliente/moneda.

La forma del mapa tambien cambia frente al detalle por el mismo motivo:
`EntityDetailPageController::relationLabels()` devuelve `campo => etiqueta`
(una sola fila, un solo valor posible por campo); la version del listado
devuelve `campo => valor => etiqueta` (igual que `enumLabels`/
`enumSourceLabels` siempre hicieron) porque CADA FILA puede traer un valor
distinto para el mismo campo.

`entity/list.html.twig` resuelve el valor de cada celda UNA vez, antes de
decidir que pintar (booleano, link a detalle de la primera columna, link
`tel:`/`mailto:`/`http(s)`, o texto plano) - asi la primera columna (el
link a detalle) y cualquier otra comparten la misma resolucion, por si
algun dia una entidad usa un campo Lista/relacion como su campo
identificador. Mismo criterio "revelar lo minimo" que el resto del motor:
un valor que no aparece en ningun mapa (catalogo vacio, entidad fuente sin
lectura para este actor, fila relacionada borrada) simplemente no se toca,
cae al valor crudo - nunca a un texto inventado.

## Deliberadamente fuera de esta version

- Ningun cambio de datos ni de esquema - los puntos 1, 3 y 4 son PHP/Twig/JS
  puros; el punto 2 quedo sin ningun cambio de codigo, ver arriba.
- Ningun mecanismo generico de "resolver cualquier tipo de referencia" que
  unifique `relationLabels()`/`enumSourceLabels()` en un solo metodo - los
  dos siguen siendo independientes, mismo criterio de duplicacion
  deliberada que ya rige en el resto del motor (ver el docblock de
  `EntityCreatePageController::relationLabels()`).
- El picker BelongsTo de `_form_fields.html.twig` durante el ALTA/EDICION
  de un registro ya tenia su propia resolucion (`relationLabels()` de esos
  dos controladores) desde antes de esta sesion - el punto 1 solo cerraba
  el hueco que faltaba en el DETALLE.

## Falta para probarlo

- En el navegador: abrir el detalle de un registro `SimulacionCredito` con
  "Cliente" cargado y confirmar que ahora se ve el nombre del cliente, no
  su id (punto 1).
- En el navegador: abrir `/entities/Moneda` y mirar que dice la primera
  columna de la tabla ("Código"/"CLP" o "Nombre"/"Peso Chileno") - el dato
  que decide cual de las dos hipotesis del punto 2 es la real, y por lo
  tanto que hace falta corregir a continuacion.
- En el navegador: abrir el listado de una entidad con un campo tipo Link
  (Web) y confirmar que el valor aparece como link clickeable, sin romper
  el link a detalle de la primera columna (punto 3).
- En el navegador: abrir cualquiera de los cuatro modals de seleccion
  (picker BelongsTo, "Seleccionar registros relacionados", "Cambiar
  usuario asignado", "Cambiar equipos") y confirmar que aparece "Buscando…"
  brevemente antes de la lista de resultados (punto 4).
- En el navegador: abrir el listado de la entidad Cliente y confirmar que
  la columna "Origen" muestra "Campaña digital" (u otra etiqueta del
  catalogo), no "campana_digital"; y el listado de cualquier entidad con un
  campo BelongsTo (como "Cliente" en `SimulacionCredito`) muestra el
  nombre del registro relacionado, no su id (ajuste posterior al punto 3).
