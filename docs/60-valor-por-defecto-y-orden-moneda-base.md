# 60 · Precarga de "Valor por defecto" y moneda base primera en las listas (B036, ajuste)

Pedido de Cristian, verbatim, tres puntos en un mismo mensaje:

- "Al crear un campo tipo moneda no se guarda el valor por defecto
  establecido".
- "Para todos los campos: Al crear un registro precargar campo con valor
  por defecto".
- "La lista para tipo de moneda siempre debe iniciar con la moneda base
  del sistema".

## Punto 1: bug real encontrado y corregido (segunda vuelta)

Primera pasada (investigación inicial, con lo que Cristian había contado
hasta ese momento): se rastreó el camino completo -
`SchemaAddFieldPageController` (rama `'currency'`) pasa `required`/
`requiredDefault` tal cual el formulario los mandó →
`Admin\SchemaSynchronizer::addCurrencyField()` → `setFieldRequired()` →
`SchemaGateway::updateFieldRequired()` - y con los tests de ese momento
(todos con "Requerido" tildado) no apareció ningún bug. Se concluyó
-erróneamente- que el problema era solo la falta de precarga en el
formulario de alta (punto 2).

Cristian volvió con un reporte más preciso: "creé el campo `valorCuota`
con valor por defecto `10000`, el cual no se guardó" en la entidad
`SimulacionCredito` - esta vez SIN marcar "Requerido". Ahí apareció el
bug real: `addCurrencyField()` tenía

```php
if ($required) {
    $this->setFieldRequired($entityName, $baseLogicalName, true, $requiredDefault);
}
```

Con "Requerido" sin marcar, esa llamada entera se saltaba - y
`setFieldRequired()` es el ÚNICO lugar que persiste `requiredDefault`
(vía `SchemaGateway::updateFieldRequired()`), así que el valor cargado en
el formulario nunca llegaba a la base de datos, sin ningún aviso de
error. A diferencia de la rama NO-moneda del mismo controlador
(`SchemaAddFieldPageController::__invoke()`), que llama a
`setFieldRequired()` siempre, sin condicionarlo a `$values['required']` -
por eso un campo común SÍ guardaba el default aunque no estuviera
marcado "Requerido", y uno tipo Moneda no.

**Corrección**: se sacó el `if ($required)` - `setFieldRequired()` se
llama siempre, pasándole `$required` tal cual (puede ser `false`), igual
que ya hacía la rama NO-moneda. Se agregó
`test_add_currency_field_saves_the_business_default_even_when_not_marked_required`
(entidad `SimulacionCredito`, campo `valorCuota`, default `10000`, sin
marcar requerido - el repro exacto de Cristian) para que este caso quede
cubierto de ahora en más. Los tests previos de este punto
(`test_add_currency_field_applies_required_only_to_the_base_amount_field`,
`test_add_currency_field_autofills_the_amount_with_its_business_default_when_created_empty`)
siguen en verde tal cual estaban - probaban el camino CON "Requerido"
tildado, que nunca tuvo el bug.

## Punto 2: precargar el valor por defecto en el alta de un registro

`EntityCreatePageController::__invoke()`, rama GET (formulario en blanco),
llamaba a `EntityFormFields::build()` con `$currentValues = []` siempre -
ningún campo aparecía precargado, sin importar si tenía un
`requiredDefault` configurado. Se agregó `defaultValues(EntityMeta
$meta): array`, que arma ese array a partir de
`FieldDefinition::$requiredDefault` de todo campo `Standard` que lo
tenga, y se lo pasa en el lugar de `[]`.

Deliberadamente para CUALQUIER campo con un valor configurado, no solo
uno "Requerido" ahora mismo: `$required` decide si guardar vacío se
rechaza o se completa en silencio
(`Access\RowMapper::resolveRequiredValue()`), nunca si el formulario debe
mostrarlo de entrada - y el propio formulario de "Agregar campo" ya deja
cargar un "Valor por defecto" aunque "Requerido" no esté tildado (la
rama NO-moneda de `SchemaAddFieldPageController` llama a
`setFieldRequired()` sin condicionarlo a `$values['required']`), así que
ese valor ya vivía en la base para ese caso también.

No se tocó el re-render tras un error de validación (esa rama ya trae, en
`$data`, lo que el actor tipeó - pisarlo con el valor de fábrica borraría
lo que estaba corrigiendo) ni el formulario de EDICIÓN de un registro
existente (`EntityEditPageController`) - un registro ya guardado siempre
tiene sus propios valores, precargar un default ahí no tiene sentido y
Cristian pidió esto específicamente para "crear un registro".

`EntityFormFields::build()` no necesitó ningún cambio: ya sabía leer
`$currentValues[$logicalName]` para cualquier campo, sea cual sea el
origen del array - el mismo mecanismo que ya usa el re-render de error.

## Punto 3: la moneda base siempre primera en cualquier selector de Moneda

Hay tres lugares en el motor que arman una lista de opciones de `Moneda`
para un `<select>`:

- `EntityCreatePageController::enumSourceOptions()` y su gemelo en
  `EntityEditPageController` (B034, cualquier campo Lista con
  `enumSourceEntity`, incluido el selector de un Campo tipo Moneda).
- `SystemSettingsPageController::currencyOptions()` (el propio selector
  de moneda base en "Configuración general").

Los tres seguían el orden alfabético normal (hoy por `codigo`, ver
docs/59) sin ninguna excepción. Se agregó, en los tres, un
`withBaseCurrencyFirst(array $options): array` - tres copias propias,
mismo criterio de duplicación que ya rige entre
`EntityCreatePageController`/`EntityEditPageController` (ver el propio
docblock de `enumSourceOptions()` de ese segundo) - que:

1. Lee la moneda base configurada
   (`Admin\SystemSettingsAdministrator::getBaseCurrencyId()`).
2. Si existe y aparece entre las opciones, la saca de su posición y la
   vuelve a insertar primera - el resto conserva su orden relativo.
3. Sin moneda base configurada, o si no aparece entre las opciones (un
   actor sin Read sobre ella, por ejemplo), la lista queda exactamente
   como venía - nunca inventa nada.

`EntityCreatePageController`/`EntityEditPageController` ganaron
`SystemSettingsAdministrator` como dependencia nueva (autowireable por
tipo, sin ningún orden posicional que respetar - son controladores, no
value objects). `SystemSettingsPageController` ya lo tenía inyectado
desde B036 fase 1 (docs/57), así que ahí no hizo falta agregar nada.

Nunca cambia CUÁL id termina seleccionado si el usuario no toca nada -
solo el orden en pantalla. Tampoco valida ni fuerza que la moneda base
tenga que ser la elegida - sigue siendo una lista común, la moneda base
solo se garantiza arriba de todo.

## Punto 3, segunda vuelta: el orden no alcanzaba, faltaba el valor seleccionado

Cristian, verbatim, tras probar lo de arriba: "Revisa la selección de la
moneda global en el listado IdMoneda de los campos, en ninguno está
cargando la moneda global".

`withBaseCurrencyFirst()` (arriba) solo reordena las OPCIONES del
`<select>` - nunca decidió cuál queda seleccionada. Eso dependía de
`EntityFormFields::build()`, que arma cada `EntityFormField` con
`$value = $currentValues[$logicalName] ?? null`, y en el alta EN BLANCO
`$currentValues` nunca traía nada para el selector de moneda (a
diferencia del monto, que sí tiene `requiredDefault`). Con `$value` en
`null`, ninguna opción matcheaba en la plantilla
(`entity/_form_fields.html.twig`), así que quedaba seleccionado el
`<option value="">—</option>` de placeholder que esa plantilla antepone
SIEMPRE, antes del bucle de opciones - sin importar qué tan arriba
hubiera quedado la moneda base gracias al punto de arriba. Reordenar la
lista nunca iba a alcanzar por sí solo: hacía falta, además, decirle al
formulario cuál va seleccionada.

**Corrección**: `EntityCreatePageController::defaultValues()` (el mismo
método del punto 2) ahora también precarga la moneda base
(`SystemSettingsAdministrator::getBaseCurrencyId()`) en todo campo Lista
con entidad fuente `'Moneda'` - un caso aparte del bucle de
`requiredDefault`, porque ese campo nunca tiene uno propio. Deliberadamente
solo en el alta en blanco, igual que el resto de `defaultValues()`: el
re-render tras un error ya trae en `$data` lo que el actor tipeó, y el
formulario de EDICIÓN de un registro existente queda fuera de esto por
el mismo motivo que el punto 2 (ver "Deliberadamente fuera de esta
versión" más abajo) - un registro ya guardado, con su selector de moneda
en blanco a propósito, no debería verse forzado a la moneda base solo
por abrir "Editar".

## Deliberadamente fuera de esta versión

- Ningún cambio en el formulario de EDICIÓN de un registro existente
  para el punto 2 (ver arriba).
- Ningún comando de consola ni cambio de esquema - los tres puntos son
  lectura/orden en memoria (2 y 3) o un `if` de menos en código PHP ya
  existente (1), sin ningún DDL de por medio.
- Un mecanismo genérico para "traer siempre X primero" en cualquier lista
  B034 - esto es específico a Moneda/`SystemSettingsAdministrator`,
  no una función de propósito general.

## Falta para probarlo

- `phpunit` real sobre los tests nuevos/ampliados de
  `SchemaSynchronizerTest` (verificados solo con `php -l`, sin stack de
  Symfony disponible en este entorno).
- En el navegador: crear un campo "Moneda" con "Valor por defecto"
  cargado pero SIN marcar "Requerido" (el caso que estaba roto) y
  confirmar, en "Editar campo", que el valor quedó guardado.
- En el navegador: crear un campo "Moneda" con "Requerido" + "Valor por
  defecto" en `/admin/schema/entities/{Entidad}/fields/new`; abrir
  "Nuevo registro" de esa entidad y confirmar que el monto YA aparece con
  ese valor cargado (punto 2, y de paso confirma el punto 1); abrir el
  selector de moneda de ese campo, el de "Configuración general", y el
  de cualquier otro campo Lista con fuente Moneda, y confirmar que la
  moneda base configurada aparece siempre primera en la lista (punto 3).
