# 58 · "Campo tipo Moneda" en entidades (B036, fase 2)

Pedido de Cristian, verbatim: "esto permite ir a lo siguiente, usar el
campo tipo Moneda en entidades, este debe permitir definir el tipo de
moneda al almacenarlo como dato, es decir, el usuario en la vista de
edición puede elegir con qué tipo de moneda se debe guardar y en un campo
secundario (o auxiliar) guardar el valor convertido. Si el usuario
posteriormente cambia el tipo de moneda del registro recalcular la
conversión, siempre respetando la tasa de conversión (Ejemplo, si la tasa
es 1 USD = 1000 CLP, y el usuario guarda primero como 2 USD, la conversión
sería 2000 USD, pero si luego cambia el tipo de moneda a 2 CLP, la
conversión sería 2 CLP, que es la moneda base del sistema)" - con
documentación de EspoCRM (Currency Rates / Multi-currency) como
referencia de cómo otro motor resuelve el mismo problema.

Fase 1 (docs/57) dejó la base: la entidad `Moneda` y "Configuración
general" con la moneda base del sistema. Esta fase es el propio "Campo
tipo Moneda" que docs/57 explícitamente había diferido.

## El problema real: el motor asume un campo = una columna

El texto de B036 pide, en el fondo, un campo compuesto: un monto, la
moneda en la que se guardó, y el valor ya convertido a la moneda base. El
candidato obvio - un `FieldType::Currency` nuevo, con sus propias reglas
de columnas - choca de entrada con un invariante que atraviesa TODO el
motor: `Access\RowMapper::toPayload()`/`toColumns()`,
`Infrastructure\Persistence\SchemaGateway`,
`Admin\SchemaSynchronizer::addField()`, `Http\EntityFormFields` y cada
plantilla de formulario/detalle asumen, sin excepción, que un
`FieldDefinition` lógico corresponde a EXACTAMENTE una columna física. Un
`FieldType::Currency` real habría significado enseñarle a esa cadena
entera a manejar un campo de 2-3 columnas - una cirugía profunda y
riesgosa para una sola funcionalidad, con un radio de impacto que toca
prácticamente cada capa del motor.

## La alternativa: componer, no inventar un tipo nuevo

Antes de escribir código se investigó qué piezas YA existían que
resolvieran una parte del problema:

- B032 (motor de fórmulas, `Infrastructure\Formula\
  SymfonyFormulaEvaluator`): un script por entidad, "campo: expresión",
  evaluado en cada `create()`/`update()`. Su función `related(relación)`
  ya lee, con acceso elevado, un campo de OTRO registro.
- B034 ("Lista con entidad fuente", `FieldType::Enum` +
  `FieldDefinition::$enumSourceEntity`): un `<select>` cuya propia columna
  guarda el id del registro elegido - Moneda es exactamente ese tipo de
  campo.

Con esas dos piezas, "Campo tipo Moneda" deja de ser un tipo nuevo: es
TRES campos comunes que ya el motor sabe crear, más una línea de fórmula
que ya el motor sabe evaluar. Se le presentaron a Cristian tres caminos -
`FieldType::Currency` real, la composición de tres campos ("híbrido"), y
un tercero intermedio - con el análisis de costo/riesgo de cada uno; eligió
el híbrido, y read-only (nunca editable a mano) para el campo calculado.

## Diseño: un bundle de tres campos, provisionado como uno solo

`Admin\SchemaSynchronizer::addCurrencyField($entityName, $baseLogicalName,
$baseColumnName, ...)` crea, en este orden:

1. **`{base}`** (Decimal) - el monto, tal cual lo escribe el usuario.
   "Requerido"/"Datos personales" del formulario "Agregar campo" aplican
   SOLO acá.
2. **`{base}MonedaId`** (Enum con `enumSourceEntity = 'Moneda'`, B034) - el
   selector de moneda. Siempre anulable, misma restricción que ya aplica
   `addField()` a cualquier campo Lista recién creado.
3. **`{base}Convertido`** (Decimal, `FieldDefinition::$computed = true`) -
   el resultado. Nunca editable a mano.

y agrega al script de fórmula de la entidad (creándolo si no existía, o
sumando una línea más si ya tenía otras) la línea:

```
{base}Convertido: related("{base}MonedaId") ? {base} * related("{base}MonedaId")['tasaConversion'] : null
```

`/admin/schema/entities/{entity}/fields/new` ofrece esto como una única
opción más en el desplegable "Tipo" ("Moneda") - el mismo par
nombre-lógico/columna-física del formulario de siempre nombra el monto;
los otros dos campos del bundle se derivan del nombre base
(`{base}MonedaId`/`{base}Convertido`, columnas en snake_case del mismo
nombre) sin pedirle al administrador seis campos para una sola fila del
formulario.

### El bug real que apareció al verificar la fórmula generada

La primera versión de la línea de fórmula era
`{base}Convertido: {base} * related("{base}MonedaId")['tasaConversion']`,
sin ninguna guarda. Se verificó su comportamiento real bajando el código
fuente de `symfony/expression-language` y ejecutando la evaluación contra
él (no de memoria): en cuanto `related("{base}MonedaId")` devuelve `null`
- el estado NORMAL de un registro nuevo antes de elegir moneda, ya que
esta versión no autocompleta la moneda del sistema (ver "Deliberadamente
fuera de esta versión" más abajo) - indexar `[...]` sobre ese `null`
revienta con `RuntimeException: Unable to get an item of non-array`. Osea:
la primera versión de este campo habría roto el guardado de CUALQUIER
registro en una entidad con un "Campo tipo Moneda", en cuanto alguien
guardara sin moneda seleccionada todavía.

Se probó también si `?? null` alcanzaba para evitarlo (más simple que un
ternario) - no alcanza: el `NullCoalesceNode` de ExpressionLanguage solo
propaga la marca "no revientes si es null" cuando el nodo a su izquierda
es DIRECTAMENTE el acceso `[...]`, y acá ese acceso queda anidado dentro
de una multiplicación (`{base} * related(...)[...]`), no en la raíz de la
expresión. La forma que sí funciona, confirmada con el evaluador real, es
el ternario:

```
related("{base}MonedaId") ? {base} * related("{base}MonedaId")['tasaConversion'] : null
```

que llama a `related()` dos veces a propósito (una vez como guarda, otra
para leer `tasaConversion`) - no hay forma de asignar a una variable
intermedia dentro de una sola expresión de ExpressionLanguage, y cada
línea del script ya es, por diseño (ver el docblock de
`SymfonyFormulaEvaluator`), una expresión independiente. El costo es un
`SELECT` de más por PK cuando SÍ hay moneda seleccionada (2 en vez de 1) -
aceptable, sigue siendo O(1) por línea de fórmula, nunca una consulta
dentro de un loop.

Verificado también contra el ejemplo exacto de Cristian: 2 USD a una tasa
de 1000 da 2000; cambiar la moneda del mismo registro a CLP (la moneda
base, tasa 1) da 2 - la tasa de la NUEVA moneda se aplica al monto YA
GUARDADO, nunca se reescala el monto en sí. Cubierto por
`SchemaSynchronizerTest::
test_add_currency_field_recomputes_conversion_when_the_records_currency_changes()`.

## `related()` generalizado para leer un campo B034, no solo una relación

`SymfonyFormulaEvaluator::resolveRelated()` antes solo sabía resolver una
`RelationDefinition` declarada (BelongsTo/LinkParent). Ahora, cuando
`$relationName` no nombra ninguna relación, revisa si es un campo B034
(`FieldType::Enum` con `$enumSourceEntity` seteado) y lo resuelve igual -
la diferencia mecánica es que una relación real vive en
`{relationName}Id` (columna aparte), mientras que un campo B034 YA ES el
id (su propia columna), así que se lee sin sufijo. El resto del mecanismo
(`fetchRow($table, $id, scope: null)`, acceso elevado documentado,
mapeado con `RowMapper::toPayload()`) es idéntico al camino existente.

## `FieldDefinition::$computed`, un eje nuevo y genérico

`is_computed` (columna nueva en `xplaya_field_definition`, regla 15) marca
un campo cuyo valor SIEMPRE lo recalcula la fórmula de la entidad al
guardar - nunca un dato que el usuario tipea. No es exclusivo de Moneda:
es un flag genérico, reutilizable para cualquier campo futuro calculado
por fórmula. `Access\FieldSecurity::editableFields()` es el único lugar
que lo lee - filtra el campo de la lista de editables DESPUÉS de calcular
el conjunto normal por rol, sin tocar `readableFields()` (comparten el
mismo `fieldsWhere()` interno): un campo `$computed` sigue siendo
perfectamente legible, solo nunca aceptado en un payload de escritura
(`RowMapper::toColumns()` ya rechaza cualquier campo fuera de lo editable,
sin necesidad de un caso especial). `DataAccess::applyComputedFields()`
sigue escribiéndolo igual que a cualquier otro campo de la fórmula, porque
ese camino nunca pasa por `editableFields()`.

`SchemaGateway::markFieldComputed($id)` es un setter de una sola
dirección (`false -> true`), mismo patrón que `markFieldReady()` -
`Admin\SchemaSynchronizer::addCurrencyField()` es hoy su único llamador,
siempre sobre un campo recién creado por el mismo método.

## Efecto colateral: `addField()` ahora devuelve el id del campo

`SchemaSynchronizer::addField()` descartaba el `$fieldId` que su método
interno `provisionField()` ya calculaba. `addCurrencyField()` necesita ese
id para marcar el tercer campo como `computed` sin una consulta aparte, así
que el tipo de retorno pasó de `void` a `string`. Revisado: ningún llamador
existente (comando de consola, controlador, tests de integración) leía ese
valor, así que el cambio es seguro.

## Ajuste de visualización pedido después de probarlo

Al probar el campo en vivo, Cristian confirmó que los tres campos se
separan bien ("veo que se separa en 3: campo creado, campo de conversión y
Moneda ID. Está bien") pero, ante la propuesta de generalizar "cada tipo de
campo con su propio widget UX" (conectándolo con B035, Link con selector
de plantilla), pidió explícitamente DETENERSE ahí: "Detente y haz lo
siguiente: en el caso de CAMPOMonedaId, usar siempre el label 'Moneda'. En
el modo vista (no edición) anteponer '\$' antes del CAMPO de moneda. Omite
todo lo demás que hemos hablado, con lo que está ahora y configuración de
layout es suficiente para juntar campos" - confirmando después, al
preguntarle cuál de los dos montos, "a los dos montos (recomendado)".

Dos cambios mínimos, puramente de presentación - ninguno toca
`Http\EntityFormFields`, `_form_fields.html.twig`, ni agrega ninguna
columna/flag nuevo a `FieldDefinition`:

- **Label fijo "Moneda"**: `addCurrencyField()` llama ahora a
  `setLabel($entityName, "{base}MonedaId", 'Moneda')` de forma
  incondicional (nunca depende de `$label`/`$labelPlural`, que son del
  monto) - el selector de moneda de CUALQUIER campo de este bundle, en
  cualquier entidad, muestra siempre el mismo nombre, en vez de lo que
  `humanize("{base}MonedaId")` hubiera producido (algo como "Monto Moneda
  Id").
- **"\$" delante del monto, solo en modo vista**:
  `EntityDetailPageController::moneyFields($meta)` (nuevo, mismo patrón que
  `fieldFormats()`/`enumLabels()` ya existentes en ese controlador) detecta
  por CONVENCIÓN DE NOMBRE - sin ninguna metadata nueva, instrucción
  explícita de Cristian ("con lo que está ahora... es suficiente") - que un
  campo Decimal "X" (o "XConvertido") pertenece a un bundle de moneda
  cuando existe un campo hermano "XMonedaId" que sea Enum con
  `enumSourceEntity = 'Moneda'`. `entity/detail.html.twig` antepone "\$" al
  valor solo cuando ese mapa lo marca - el monto y su calculado, nunca el
  selector en sí - y solo en modo vista; el formulario de edición no
  cambia.

## Deliberadamente fuera de esta versión

- **Sin autocompletar la moneda del registro a la moneda base del
  sistema**: el selector nace vacío, como cualquier campo Lista nuevo. El
  guard `related(...) ? ... : null` de la fórmula existe precisamente
  porque esta omisión es real, no un descuido.
- **"Requerido"/"Datos personales" nunca se cascadean** al selector de
  moneda ni al calculado - aplican solo al monto.
- **Sin comando de consola** (`xplaya:schema:add-currency-field`) - a
  diferencia de `addField()`/`AddFieldCommand`, esta opción vive solo en
  `/admin/schema/entities/{entity}/fields/new`.
- **Sin atomicidad real entre los tres campos y la fórmula**: el DDL de
  MySQL/MariaDB hace commit por sentencia de todas formas, así que una
  atomicidad más fuerte que la que `provisionField()` ya da POR CAMPO
  nunca fue alcanzable, la intentara este método o no.
- **`findFieldDefinition()` no devuelve `computed`** - solo
  `findReadyFields()` (la que alimenta la construcción de
  `FieldDefinition`) lo necesita.
- **Sin widget visual compuesto en el formulario de edición**: los tres
  campos se siguen viendo como tres filas normales del formulario (Decimal,
  `<select>` de B034, Decimal de solo lectura) - cero cambios en
  `Http\EntityFormFields` ni en `_form_fields.html.twig`. Lo único que sí
  cambió, y solo en modo VISTA, es el label fijo del selector y el "\$"
  delante de los montos (ver la sección de arriba) - ningún widget
  compuesto real, tal como Cristian pidió explícitamente.

## Falta para probarlo

- Aplicar `database/migraciones/58-campo-tipo-moneda.sql` en una base ya
  existente (`database/schema.sql` ya refleja la forma final para una
  instalación nueva).
- `phpunit`/`deptrac` reales - los cambios se verificaron con `php -l`
  (sintaxis) y, para la línea de fórmula generada, con una ejecución real
  y aislada del parser/evaluador de `symfony/expression-language` contra
  los seis casos descritos arriba (moneda extranjera, moneda base, sin
  moneda seleccionada, monto vacío, la versión vieja sin guarda
  reventando como se esperaba, y el parseo de la expresión final) - nunca
  contra el stack completo de Symfony, que este entorno no puede levantar.
- En el navegador: crear una entidad de prueba, agregar un campo "Moneda"
  desde "Agregar campo", confirmar que aparecen los tres campos en el
  formulario (monto editable, selector de moneda editable, calculado de
  solo lectura) y que guardar/cambiar de moneda reproduce el ejemplo
  exacto de Cristian (2 USD a 1000 -> 2000; cambiar a la moneda base -> 2).
  Confirmar también, en la vista de detalle (no en el formulario): que el
  selector de moneda siempre dice "Moneda" sin importar el nombre del
  campo base, y que el monto y su calculado aparecen con "\$" delante
  ("\$2.000", no "2.000").
