# Setup IA: contrato del plan

Este documento define el formato del **plan**: el texto estructurado que la IA devuelve en el paso 2 y que xPlaya muestra, valida y ejecuta en los pasos 3 y 4. Está implementado. La lista de operaciones y sus argumentos la define `Admin/SetupIa/OperationCatalog.php`; las validaciones, `SetupPlanParser` y `SetupPlanValidator`.

## 1. La idea en simple

El plan es una **lista ordenada de operaciones**. Cada operación hace una sola cosa sobre xPlaya (crear una entidad, agregar un campo, crear una relación) y lleva una frase de motivo que lee el usuario. Si una operación se borra o se edita en el paso 3, el resto del plan se vuelve a validar. Nada se ejecuta hasta que el usuario acepta.

La IA recibe tres cosas, todas de solo lectura:

1. El **bloque de contexto** (`setup-ia-contexto-xplaya.md`): qué puede hacer xPlaya.
2. La **foto del esquema actual**: qué entidades, campos y relaciones existen hoy (solo estructura, nunca registros). La genera el sistema en cada solicitud, ver la sección 2.
3. La **instrucción** del usuario.

## 2. Foto del esquema actual

Se arma por sistema, sin intervención del usuario, desde el mismo catálogo que xPlaya ya usa para funcionar (`EntityMetaProviderInterface`). Ese catálogo solo conoce las entidades de xPlaya, las de código y las creadas desde Entity Manager, así que cualquier tabla ajena a xPlaya queda fuera por construcción.

El catálogo ya se invalida cada vez que se modifica el esquema (`invalidate()`), por lo que la foto nunca queda desactualizada. Por eso no se mantiene un archivo aparte: un archivo sumaría una segunda copia que podría quedar desfasada ante un cambio hecho por una migración SQL directa.

Contenido de la foto, por entidad: nombre, etiqueta, campos (nombre, tipo, obligatorio, valores de Lista o entidad fuente), relaciones (nombre, tipo, entidad destino) y el script de fórmula si existe. Más la moneda base. Los campos internos (contraseñas, banderas de administrador) no se incluyen.

## 3. Forma del plan

```json
{
  "version": 1,
  "resumen": "Inventario básico para una carnicería: productos, categorías y movimientos de stock.",
  "operaciones": [
    {
      "id": "op1",
      "op": "createEntity",
      "motivo": "Los productos que vende la carnicería.",
      "args": { "name": "Producto", "table": "producto", "label": "Producto", "labelPlural": "Productos" }
    },
    {
      "id": "op2",
      "op": "addField",
      "motivo": "Código interno para identificar cada producto.",
      "args": { "entity": "Producto", "name": "sku", "column": "sku", "type": "string", "label": "SKU" }
    },
    {
      "id": "op3",
      "op": "createRelation",
      "motivo": "Cada producto pertenece a una categoría.",
      "args": {
        "manyEntity": "Producto", "oneEntity": "Categoria",
        "belongsToName": "categoria", "hasManyName": "productos", "fkColumn": "categoria_id"
      }
    }
  ],
  "supuestos": ["Se vende por kilo o por unidad; el precio se maneja en la moneda base."],
  "noSoportado": [
    { "requerimiento": "Stock calculado a partir de los movimientos",
      "alternativa": "Campo stockActual editable en Producto" }
  ]
}
```

Reglas de la forma: `modulo` (`{"nombre": "...", "icono": "..."}`) es opcional y nombra el grupo de menú de las entidades nuevas. `version` es 1. `id` es único dentro del plan (`op1`, `op2`...). `motivo` es obligatorio y en una sola frase. `supuestos` y `noSoportado` pueden ir vacíos, pero siempre presentes. El orden de `operaciones` es el orden de ejecución.

## 4. Operaciones permitidas

La lista es cerrada: cualquier otra `op` se rechaza. Los argumentos con `?` son opcionales.

| `op` | Argumentos | Qué hace |
|---|---|---|
| `createEntity` | `name`, `table`, `label?`, `labelPlural?`, `ownScope?` (true), `teamScope?` (true), `editableByDefault?` (false) | Crea una entidad nueva con `name` y `detail` incluidos |
| `enableCustomization` | `name` | Permite agregar campos a una entidad definida en código (hoy solo Task) |
| `addField` | `entity`, `name`, `column`, `type`, `nullable?` (true), `default?`, `personalData?` (false), `label?`, `labelPlural?`, `helpText?`, `linkTemplate?`, `validationPattern?`, `datePrecision?`, `extraColumns?`, `autonumberPrefix?`, `autonumberPad?`, `autonumberStart?` | Agrega un campo |
| `addCurrencyField` | `entity`, `baseName`, `baseColumn`, `label?`, `labelPlural?`, `required?`, `requiredDefault?`, `personalData?`, `helpText?` | Agrega un campo Moneda (monto, moneda y valor convertido) |
| `addEnumValue` | `entity`, `field`, `value`, `label` | Agrega una opción fija a un campo Lista |
| `setFieldEnumSource` | `entity`, `field`, `sourceEntity` | Hace que un campo Lista tome sus opciones de otra entidad |
| `setFieldRequired` | `entity`, `field`, `required`, `requiredDefault?` | Marca un campo como obligatorio |
| `setFieldDefaultExpression` | `entity`, `field`, `expression` | Valor por defecto calculado de un campo para registros nuevos (`currentUser()`, `lookup()`) |
| `setFieldReadOnly` | `entity`, `field`, `readOnly` | Marca un campo como solo lectura para personas e integraciones externas; las fórmulas y reglas automáticas siguen pudiendo escribirlo |
| `setFieldDependencies` | `entity`, `rules` (`field`, `effect`: `visible`/`hidden`/`required`/`readonly`, `whenField`, `operator`, `values?`) | Dependencias entre campos: un campo se muestra, obliga o queda de solo lectura según el valor de otro; `field` también puede ser una relación creada por el plan o por un administrador, solo con `readonly` (bloquea agregar, seleccionar, quitar y modificar sus registros desde este); reemplaza todas las de la entidad |
| `createRelation` | `manyEntity`, `oneEntity`, `belongsToName`, `hasManyName`, `fkColumn` | Relación uno a muchos |
| `createOneToOneRelation` | los mismos que `createRelation` | Relación uno a uno |
| `createManyToManyRelation` | `entityA`, `nameOnA`, `entityB`, `nameOnB`, `viaTable` | Relación muchos a muchos con tabla puente |
| `setEntityFormula` | `entity`, `script` | Guarda la fórmula de la entidad (una línea `campo: expresión` por campo) |
| `addAutomationRule` | `entity`, `name`, `event`, `conditions`, `actions`, `executionMode?` (`atomic`), `schedule?`, `repeatPolicy?` | Crea una regla automática (origen `setupIa`) que corre al crear, modificar o borrar un registro, o por horario; ver docs/83 |
| `defineReport` | `entity`, `name`, `chart` (`kpi`/`bar`/`stackedBar`/`line`/`pie`/`radar`), `measures` (lista de `{alias, function, field?, filters?, denominatorFilters?}`), `groupBy?`, `groupGranularity?`, `seriesBy?`, `seriesGranularity?`, `filters?` (mapa), `periodField?`, `format?`, `measureFormats?` (mapa), `levels?` (lista de `{field, granularity?}`) | Crea un informe sobre una entidad (docs/105) |
| `defineDashboard` | `name`, `panels` (lista de `{report, width, height?, drillDown?}`), `roles?` (nombres de rol) | Crea un tablero con un panel por informe; sin roles lo ve solo el administrador |
| `placeReport` | `report`, `entity`, `destination` (`aboveDetail`/`rightOfDetail`/`aboveList`) | Muestra un informe dentro del detalle o sobre el listado de una entidad |
| `definePrintTemplate` | `entity`, `name`, `body`, `header?`, `footer?`, `paperSize?` (`A4`/`Letter`/`Legal`), `orientation?` (`portrait`/`landscape`), `fileName?` | Crea una plantilla de impresión a PDF de un registro (Twig en sandbox); ver docs/98 |
| `setListColumns` | `entity`, `columns`, `widths?` | Columnas del listado |
| `setSmallListColumns` | `entity`, `columns`, `widths?` | Columnas de la tabla compacta del hijo |
| `setDetailLayout` | `entity`, `rows` | Distribución del detalle y el formulario |
| `setSmallDetailLayout` | `entity`, `rows` | Distribución del formulario compacto del modal |
| `addEntityToModule` | `entity` | Deja una entidad nueva dentro del grupo de menú declarado en `modulo` |

Valores válidos de `type`: `string`, `phone`, `email`, `location`, `autonumber`, `link`, `text`, `int`, `decimal`, `bool`, `date`, `time`, `datetime`, `enum`, `actions`, `file`, `files`. `linkTemplate`: `mailto`, `tel`, `url`, `whatsapp`. `datePrecision`: `full`, `month`.

## 5. Validaciones antes de ejecutar

Se corren al recibir el plan y de nuevo después de cada edición del usuario. Cada error indica la operación (`id`) y el motivo. Con un solo error el botón "Ejecutar" queda desactivado.

**Forma**

- V1. JSON válido, `version` igual a 1, todas las claves presentes.
- V2. `op` pertenece a la lista de la sección 4.
- V3. Cada operación trae todos sus argumentos obligatorios y ninguno desconocido.
- V4. Los `id` no se repiten.
- V5. Formato de nombres (reglas del contrato, más estrictas que el motor a propósito): `name` de entidad en PascalCase ASCII; `table` y `column` con `^[a-z][a-z0-9_]*$`; nombres de campo y de relación en camelCase.

**Contra el esquema**

- V6. Se valida contra un **estado simulado**: la foto del esquema actual más lo que van creando las operaciones anteriores del mismo plan. Una operación solo puede referirse a lo que existe en ese estado.
- V7. Un `createEntity`, `addField` o nombre de relación no puede repetir un nombre que ya exista en esa entidad (incluye el campo `{belongsToName}Id` que crea una relación).
- V8. Una entidad o campo referido por una operación posterior debe haberse creado antes en el plan o existir en la foto.

**Campos**

- V9. `nullable: false` exige `default`; los tipos `text`, `enum`, `actions`, `file`, `files` y `autonumber` no admiten `default` ni ser obligatorios en la base (`file` guarda un archivo por campo; `files`, varios).
- V10. `linkTemplate` solo con `type: link` (y es obligatorio ahí); `datePrecision` solo con `date`; `validationPattern` solo con `string` o `text`, máximo 255 caracteres y debe compilar como expresión regular; `helpText` máximo 500.
- V11. `addEnumValue` solo sobre campos `enum`; el `value` no se repite dentro del campo. Un campo `enum` usa valores fijos o una entidad fuente, no ambos.

**Relaciones**

- V12. En una autorrelación (`manyEntity` igual a `oneEntity`), los dos nombres deben ser distintos. `fkColumn` y `viaTable` no pueden chocar con columnas o tablas existentes. Una relación uno a uno no se repite para el mismo par de nombres.

**Fórmulas**

- V13. Cada línea tiene la forma `campo: expresión`; el campo destino existe y no es interno; la expresión compila (se reutiliza el validador de fórmulas que ya existe en xPlaya); `related('x')` apunta a una relación del lado "muchos" o a un campo Lista con entidad fuente. En `setFieldDefaultExpression` el campo existe, la expresión (máximo 500 caracteres) compila y cada `lookup('Entidad', ...)` nombra una entidad que existe en ese punto del plan.

**Reglas automáticas**

- V17. La regla se valida contra el esquema simulado del plan: la entidad y lo que nombra deben existir en ese punto; `event` y `executionMode` válidos; la forma de `conditions` y `actions` es la del motor; los campos, relaciones y fórmulas existen y compilan; un campo que se suma o resta es numérico; una regla eventual de borrado solo crea registros. Los problemas salen todos juntos, cada uno con su ruta (`actions[0].field: ...`).

**Plantillas de impresión**

- V19. Informes, tableros y colocaciones. `defineReport`: la entidad existe en ese punto del plan; `name` tiene entre 1 y 150 caracteres y no se repite (ni en el plan ni con un informe ya guardado); `chart`, funciones y granularidades son valores conocidos; el informe se comprueba con las mismas reglas que lo rechazan al guardarlo a mano (campos que existen, campo numérico para `sum`/`avg`, granularidad solo en fechas, lo que pide cada gráfico, niveles del desglose), contra los campos que el plan crea; `createdAt` y `modifiedAt` siempre existen. `defineDashboard`: nombre válido y no repetido en el plan, `roles` es una lista de nombres, cada panel apunta a un informe definido antes (en el plan o ya guardado) con `width` y `height` enteros entre 1 y 12. `placeReport`: el informe existe, la entidad existe, el lugar es válido y, dentro de un registro, el informe tiene una única relación hacia la entidad. Un rol que no existe se descubre al ejecutar: la operación falla sin crear el tablero.
- V18. La entidad existe en ese punto del plan; `name` tiene entre 1 y 150 caracteres y no se repite para la misma entidad dentro del plan; `paperSize` y `orientation` son valores válidos; `body` no está vacío; cada parte (`body`, `header`, `footer`, `fileName`) compila dentro del mismo sandbox que rechaza la plantilla al guardarla a mano (sin `include`, `raw`, funciones ni llamadas a métodos). No se comprueba contra la base que el nombre ya exista: si choca, la operación falla al ejecutarse.

**Vistas**

- V14. Todo campo nombrado en `columns` o `rows` existe en la entidad; los anchos de celda son enteros de 1 a 12 y cada fila suma como máximo 12; un campo no aparece dos veces en el mismo detalle.

**Módulo de menú**

- V16. `addEntityToModule` exige que el plan declare `modulo`, que la entidad exista en ese punto y que no se repita.

**Límites**

- V15. Como máximo 60 operaciones y 10 entidades nuevas por plan (valores iniciales, ajustables).

## 6. Ejecución

Las operaciones se ejecutan una por una, en orden. Cada una pasa por los estados `pendiente`, `ejecutando`, `hecha` o `fallida`. La pantalla muestra el avance en vivo.

- **Si una operación falla**, la ejecución se detiene en ella. Las anteriores quedan aplicadas (los cambios de esquema no se pueden deshacer) y las siguientes quedan `pendiente`. El usuario ve cuáles se aplicaron y por qué falló la otra.
- **Reanudar**: el usuario corrige la operación fallida (o la borra) y reanuda. Se vuelve a validar desde la fallida contra el esquema real, que ya incluye lo aplicado, y las operaciones hechas no se repiten.
- Solo un usuario administrador puede abrir Setup IA y ejecutar un plan.

## 7. Cómo calza con los cuatro pasos de la pantalla

1. **Instrucción**: un cuadro de texto. Se envía a la IA junto con el bloque de contexto y la foto del esquema.
2. **Plan**: la IA devuelve el JSON; xPlaya lo valida y lo muestra en un editor de texto, con las listas de `supuestos` y `noSoportado` aparte.
3. **Aceptar o modificar**: el usuario edita el JSON directamente (borrar, cambiar argumentos, reordenar). Cada cambio dispara las validaciones y los errores se listan con el `id` de la operación afectada.
4. **Ejecutar**: avance operación por operación, con la opción de reanudar descrita arriba.

## 8. Decisiones tomadas

1. **Foto del esquema**: generada por el sistema en cada solicitud desde el catálogo de xPlaya, sin archivo aparte (sección 2).
2. **Edición del plan**: editor de JSON en esta versión.
3. **Historial**: los planes que terminan de ejecutarse quedan registrados (`xplaya_setup_plan_run`).
4. **Proveedor de IA**: proveedor, modelo y clave se configuran en `/admin/settings`; las variables de entorno del servidor siguen sirviendo como respaldo.
5. **Límites**: 60 operaciones y 10 entidades nuevas por plan.
6. **Permisos y menú**: los permisos los resuelve el sistema (acceso total a los roles configurados así); del menú, el plan solo puede agrupar las entidades nuevas en un módulo.
