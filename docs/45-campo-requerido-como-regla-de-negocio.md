# 45 — "Requerido" como regla de negocio, separada de NOT NULL

## Pedido

"Se abrió otro caso acá en relación al campo obligatorio. Estoy entendiendo
que estás aplicando la obligatoriedad en base a la lógica de la base de
datos, que está bien y es seguro. Esto pueden tender a chocar con futuros
cambios de reglas de negocio, como por ejemplo que `description` sea
obligatorio en el futuro (o no). En base a lo anterior, separemos la lógica
de la base de datos de la UX, entonces, definamos el campo llamado
'Requerido' en reemplazo del obligatorio, donde el administrador decida si
es requerido o no, y opcionalmente con el valor por defecto. Si no se
define uno por defecto, por sistema, completar ese valor con el aceptado
por el tipo de campo en la base de datos, el cual puede ser NULL, ''. En el
fondo, que sea más cómodo para el administrador, futuros cambios de regla
de negocio, UX. La capa de integridad de datos y seguridad manejarlo en la
capa de Modelo, para por ejemplo, resguardar integridad y/o seguridad si se
envían los datos por API externa."

El ítem 44 (checkbox "Obligatorio (NOT NULL)" en creación y edición de
campo) ataba la obligatoriedad directamente a la restricción `NOT NULL` de
la columna física. Cristian, probándolo, identificó el riesgo de fondo:
una regla de negocio ("este campo hace falta") y una restricción de
esquema (`ALTER TABLE ... NOT NULL`) son dos cosas distintas que ese
checkbox fundía en una sola, y una tiende a chocar con la otra apenas el
negocio cambia de idea sin que la base de datos tenga por qué enterarse.

## Por qué esta arquitectura

**Dos conceptos que hasta ahora eran uno solo.** `nullable`/`NOT NULL`
describe la COLUMNA: qué acepta MySQL/MariaDB al escribir una fila, y solo
se puede endurecer con un `ALTER TABLE` (el motor de docs/44, que backfillea
antes de tensar la columna). "Requerido" describe el NEGOCIO: si un
formulario o una integración externa puede guardar sin ese dato. Antes de
este ítem, la única manera de pedir "este campo hace falta" era `NOT NULL`,
así que cualquier cambio de política de negocio ("que `description` sea
obligatorio en el futuro, o no") exigía tocar el DDL de la tabla - lento,
arriesgado en una tabla grande, y completamente ajeno a lo que en realidad
estaba cambiando.

**Dónde se hace cumplir: la capa de Modelo, no la base de datos.**
Cristian fue explícito: "la capa de integridad de datos y seguridad
manejarlo en la capa de Modelo, para... resguardar integridad y/o
seguridad si se envían los datos por API externa." `Access\RowMapper::
toColumns()` es exactamente esa capa - el único lugar donde ya viven las
validaciones de FORMA que este motor aplica a un valor de escritura
(`FieldFormat` para Teléfono/Correo/Web, el catálogo de un `Enum`). Un
alta o una edición, vengan del formulario web
(`EntityCreatePageController`/`EntityEditPageController`) o de la API
externa (`Http\Controller\CreateEntityController`/`UpdateEntityController`,
`POST /api/entities/{type}`), convergen las dos en
`DataAccess::create()`/`update()`, que llaman a `toColumns()` - así que
"Requerido" cubre ambos caminos sin escribir la regla dos veces y sin que
la API externa pueda esquivarla mandando el campo vacío a propósito.

**Un valor de respaldo NUEVO y SEPARADO del "Valor por defecto" que ya
existía.** El "Valor por defecto" de docs/44 (`default_value`) está atado
al DDL: pasa por `addColumn()`/`modifyColumn()`, así que hereda todas las
restricciones de esa capa - un "Texto largo" nunca puede tenerlo (MySQL/
MariaDB no admite `DEFAULT` en columnas `TEXT`), un `Enum` administrado
tampoco (ese valor no se valida contra el catálogo). Reusar esa misma
columna para "Requerido" habría heredado esas mismas restricciones sin
ninguna necesidad real - nada en un respaldo de NEGOCIO exige que la base
de datos pueda aplicarlo como `DEFAULT` de columna. Por eso
`required_default` es una columna nueva, pura metadata, que
`SchemaSynchronizer::setFieldRequired()` escribe directo a
`field_definition` sin pasar jamás por `addColumn()`/`modifyColumn()` -
esto es lo que permite que un "Texto largo" o una "Lista" sean "Requerido"
con un respaldo, algo que docs/44 nunca pudo ofrecer.

**Qué pasa si no hay respaldo configurado y el dato llega vacío: se
rechaza, nunca se completa con `NULL`/`''` en silencio.** El pedido
sugería una tercera opción ("completar con el valor aceptado por el tipo
de campo, que puede ser NULL, ''"), pero eso es exactamente el patrón que
el resto de este motor ya rechaza a propósito (`addField()`: "A NOT NULL
field needs an explicit default - MariaDB fills silence with implicit
values... instead of stopping you"). Puesto a elegir entre autocompletar
en silencio o frenar el guardado, la decisión (confirmada con Cristian)
fue frenarlo: un dato "Requerido" sin valor y sin respaldo configurado
tira `RequiredFieldMissingException` en vez de inventar un `NULL`/`''` que
después nadie pidió.

**Un campo nuevo nace siempre anulable a nivel de base de datos.** Desde
este ítem, `field_new.html.twig` ya no ofrece ningún control de
nulabilidad - `SchemaSynchronizer::addField()` se sigue llamando con
`nullable: true, defaultValue: null` siempre. "Requerido" (con su propio
respaldo, opcional) es la única manera de pedir que un campo haga falta,
tanto al crearlo como después, editándolo - sin distinción entre las dos
pantallas, como pidió Cristian.

**El motor de NOT NULL de docs/44 queda en el motor, dormido, no
eliminado.** `SchemaSynchronizer::editField()` conserva
`$relaxToNullable`/`$requireNotNull` y su backfill explícito -
`SchemaEditFieldPageController` simplemente los deja siempre en `false` en
cada llamada, así que nunca dispara ni el backfill ni el `ALTER TABLE ...
NOT NULL` desde la UI. Alguien con una razón real para endurecer una
columna a nivel de base de datos (una migración futura, un caso de
integridad que sí necesite la garantía del motor) lo sigue teniendo
disponible llamando a `editField()` directo - solo se retiró el control
de la pantalla de administración, no la capacidad.

**Gap encontrado de paso: dos excepciones de FORMA que nunca llegaban a la
API externa con un 422 prolijo.** Al tocar `ApiExceptionListener` para
mapear la nueva `RequiredFieldMissingException`, apareció que
`InvalidFieldFormatException` (Teléfono/Correo/Web con formato inválido) e
`InvalidEnumValueException` (valor fuera del catálogo de una Lista) NUNCA
habían sido agregadas a ese `match()` - un valor de formato inválido o un
`Enum` fuera de catálogo, mandado por la API externa, explotaba genérico
en vez de devolver un 422 igual que el formulario web ya rechaza esos
mismos casos. Confirmado con Cristian, se corrigió de paso ya que el
archivo se estaba tocando de todas formas.

## Qué se hizo

- **`database/schema.sql`**: dos columnas nuevas en
  `xplaya_field_definition` - `required TINYINT(1) NOT NULL DEFAULT 0` y
  `required_default VARCHAR(255) NULL`. Un `ALTER TABLE` manual (no hay
  mecanismo de migraciones en este proyecto) que Cristian tiene que
  aplicar sobre cualquier base ya existente.
- **`Access\Meta\FieldDefinition`**: dos propiedades nuevas al final del
  constructor, `bool $required = false` y `?string $requiredDefault =
  null` - posicionales al final, así que ningún llamador existente con
  argumentos nombrados se rompe.
- **`Access\Contract\EntityDefinitionGatewayInterface`/
  `SchemaGatewayInterface`**: los shapes de retorno de
  `findReadyFields()`/`findFieldDefinition()`/`findFieldDefinitionById()`
  ganan `required`/`requiredDefault`; método nuevo
  `updateFieldRequired(string $id, bool $required, ?string
  $requiredDefault): void` - metadata pura, nunca corre DDL.
- **`Infrastructure\Persistence\SchemaGateway`**: implementa lo de arriba
  - los `SELECT` leen las dos columnas nuevas, `updateFieldRequired()` es
  un `UPDATE` directo sobre `field_definition`.
- **`Schema\DbEntityMetaProvider::businessFields()`**: pasa
  `$row['required']`/`$row['requiredDefault']` al construir cada
  `FieldDefinition` - es lo que hace que el dato llegue desde la base
  hasta `RowMapper` en tiempo de escritura.
- **`Access\Exception\RequiredFieldMissingException`**: nueva, extiende
  `AccessException` igual que `InvalidFieldFormatException`/
  `InvalidEnumValueException` - fluye por el mismo `catch (AccessException
  $e)` que los controladores web ya usan, sin tocarlos.
- **`Access\RowMapper::toColumns()`**: gana un parámetro
  `bool $enforceMissingRequired = false`. Un valor PRESENTE pero vacío
  (`null`/`''`) en un campo requerido se completa con `requiredDefault` o
  rechaza el guardado - esto corre siempre, en `create()` y `update()`
  por igual. Con `$enforceMissingRequired` en `true`, además recorre todo
  campo requerido+editable que ni siquiera vino en el payload y hace lo
  mismo - esto es lo que separa un alta (debe dejar todo resuelto) de una
  edición (decir nada de un campo debe dejarlo como estaba).
- **`Access\DataAccess`**: `create()` llama a `toColumns()` con
  `enforceMissingRequired: true`; `update()` lo deja en `false` (default).
- **`Admin\SchemaSynchronizer::setFieldRequired()`**: nuevo, metadata pura
  (nunca DDL) - funciona sobre cualquier tipo/estado de nullable, Enum y
  Texto largo incluidos. Rechaza un campo deprecated, igual que
  `editField()`.
- **`Http\EventListener\ApiExceptionListener`**: `RequiredFieldMissingException`,
  `InvalidFieldFormatException` e `InvalidEnumValueException` ahora
  mapean las tres a 422 (las últimas dos eran el gap preexistente descrito
  arriba).
- **`Http\Controller\SchemaAddFieldPageController`/
  `SchemaEditFieldPageController`**: ya no leen `notNull`; `addField()`
  siempre se llama con `nullable: true, defaultValue: null` desde alta;
  `editField()` siempre con `relaxToNullable: false, requireNotNull:
  false` desde edición (el "Valor por defecto" DDL de edición se
  conserva tal cual estaba, sin relación con "Requerido"). Los dos leen
  `required`/`requiredDefault` y llaman a `setFieldRequired()` después de
  `addField()`/`editField()`.
- **`field_new.html.twig`/`field_edit.html.twig`**: el checkbox
  "Obligatorio (NOT NULL)" desaparece de las dos pantallas, reemplazado
  por "Requerido" + "Valor de respaldo (opcional)", sin restricción de
  tipo. `field_new.html.twig` también pierde el "Valor por defecto" (DDL)
  entero - ya no tiene sentido con la columna siempre anulable.
  `field_edit.html.twig` conserva su "Valor por defecto" (DDL) tal cual
  estaba, con una nota aclarando que es un ajuste de columna separado de
  "Requerido".
- **Tests** (`backend/tests/Integration/SchemaSynchronizerTest.php`):
  `setFieldRequired()` persiste sin tocar la columna; funciona sobre
  Texto largo y Lista; se puede desactivar; rechaza campo
  desconocido/deprecated. Más una sección dedicada a `RowMapper`/
  `DataAccess`: `create()` rechaza un requerido ausente sin respaldo,
  autocompleta con el respaldo cuando lo hay, nunca pisa un valor
  explícito con el respaldo, dos campos no-requeridos ni se tocan;
  `update()` nunca fuerza un requerido ausente del payload pero sí
  rechaza vaciarlo a propósito; un `Enum` requerido autocompleta con su
  respaldo sin pasar por el catálogo.

## Qué queda fuera, a propósito

- **Sin validar `requiredDefault` contra `FieldFormat` ni contra el
  catálogo de un `Enum`.** Es un respaldo de negocio para cuando no llega
  dato, no un valor que el cliente esté mandando - decisión explícita
  (confirmada con Cristian) para no reintroducir, por la puerta de atrás,
  las mismas restricciones de tipo que motivaron separar esta columna del
  `default_value` ligado al DDL.
- **Sin UI que muestre un asterisco o `required` de HTML5 en el
  formulario de alta/edición de registros.** `Http\EntityFormFields` no
  se tocó - "Requerido" hoy se hace cumplir al guardar (mensaje de error
  claro si falta), no se anticipa visualmente en el formulario. Candidato
  a backlog si en la práctica hace falta.
- **`SchemaSynchronizer::editField()` sigue existiendo con
  `$relaxToNullable`/`$requireNotNull` intactos, solo que ninguna pantalla
  los expone.** No se borró la capacidad de docs/44 - sigue disponible
  para quien la llame directo (consola, un futuro caso real de
  integridad a nivel de base de datos).

## Qué falta para probarlo

`php -l` en los archivos PHP tocados/nuevos, balance de tags Twig sobre
`field_new.html.twig`/`field_edit.html.twig`, barrido de `docs/NN` fuera
de `.md`. Tests nuevos en `SchemaSynchronizerTest.php` como se detalla
arriba - no se corrió `phpunit` real (sin `vendor/` instalado en este
entorno: `composer install` devuelve 403 del proxy contra packagist.org).
Antes de dar el ítem por probado hace falta, como admin, aplicar primero
el `ALTER TABLE` de `database/schema.sql` (`required`/`required_default`)
sobre la base real, y después:

- Crear un campo nuevo (cualquier tipo) y confirmar que el formulario ya
  no muestra ningún control de NOT NULL, solo "Requerido" + "Valor de
  respaldo (opcional)".
- Marcarlo "Requerido" sin respaldo, crear un registro sin ese dato, y
  confirmar que el guardado se rechaza con un mensaje claro.
- Repetir con un respaldo cargado y confirmar que el registro se crea con
  ese valor.
- Editar un registro existente sin tocar el campo requerido y confirmar
  que el guardado no lo toca ni lo rechaza.
- Marcar como "Requerido" un campo "Texto largo" y uno "Lista", con
  respaldo, y confirmar que funciona en los dos (algo que "Obligatorio"
  nunca pudo ofrecer).
- Mandar, por la API externa, un valor de formato inválido (Correo/
  Teléfono/Web) y un valor de Lista fuera de catálogo, y confirmar que
  las dos devuelven 422 en vez de un error genérico.
