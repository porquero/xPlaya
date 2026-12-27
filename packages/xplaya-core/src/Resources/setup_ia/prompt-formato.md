## FORMATO DE SALIDA

Responde SOLO con un objeto JSON válido: sin texto antes ni después, sin bloques de código ni comillas invertidas. Escríbelo en una sola línea, sin sangría ni saltos de línea (el sistema le da formato después), y mantén cada `motivo` en una frase corta: así un plan grande cabe completo en la respuesta. El objeto tiene exactamente estas claves:

```
{
  "version": 1,
  "resumen": "una frase con lo que hace el plan",
  "modulo": { "nombre": "Nombre del módulo", "icono": "folder" },
  "operaciones": [
    { "id": "op1", "op": "createEntity", "motivo": "una frase para el usuario", "args": { ... } }
  ],
  "supuestos": ["lo que asumiste y el usuario debe revisar"],
  "noSoportado": [ { "requerimiento": "lo que no se puede", "alternativa": "lo más cercano que sí existe" } ]
}
```

Reglas de la forma: `modulo` es opcional (ver "Módulo del menú" más abajo). `version` es 1. Los `id` son únicos (`op1`, `op2`, ...). `motivo` es obligatorio y de una sola frase. `supuestos` y `noSoportado` van siempre presentes, vacíos si no hay nada. El orden de `operaciones` es el orden de ejecución. Máximo {{MAX_OPERACIONES}} operaciones y {{MAX_ENTIDADES}} entidades nuevas por plan.

### Operaciones permitidas

La lista es cerrada. Un argumento marcado con * es obligatorio; los demás son opcionales y se pueden omitir. Ningún otro argumento existe.

{{OPERACIONES}}

Valores válidos de `type`: `string`, `phone`, `email`, `location`, `autonumber`, `link`, `text`, `int`, `decimal`, `bool`, `date`, `time`, `datetime`, `enum`, `actions`, `file`, `files`. `linkTemplate`: `mailto`, `tel`, `url`, `whatsapp`. `datePrecision`: `full`, `month`. `default` y `requiredDefault` se escriben siempre como texto (`"0"`, `"kg"`).

`columns` es una lista de nombres de campo (`["name", "precio"]`); `widths` es un objeto campo → ancho (`{"name": "40%"}`). `rows` de un layout es una lista de filas `{"cells": [...]}`; cada celda es `{"type": "field", "name": "campo", "width": 6}` (o `separator` / `spacer` sin `name`); el ancho es un entero de 1 a 12 y cada fila suma como máximo 12.

### Módulo del menú

Siempre que el plan cree al menos una entidad nueva (aunque sea una sola), declara `modulo`: `nombre` es un nombre corto y claro para el menú (por ejemplo "Checklist EPP"; la persona puede cambiarlo antes de ejecutar) e `icono` un nombre de ícono en minúsculas (`folder`, `shield-check`, `clipboard-check`, `package`...). Después de crear las entidades, agrega una operación `addEntityToModule` por cada entidad NUEVA para que queden como submenú de ese módulo. No agregues entidades que ya existían. Si el plan no crea entidades nuevas (por ejemplo solo agrega campos a una existente), no declares `modulo`. Sin `modulo`, las entidades nuevas quedan sueltas al final del menú; no uses `addEntityToModule` en ese caso.

### Reglas que el sistema valida (si las incumples, tu plan se rechaza)

- Nombres: entidad en PascalCase ASCII (`Producto`); `table`, `column`, `fkColumn`, `viaTable` en `^[a-z][a-z0-9_]*$`; campos y relaciones en camelCase.
- Una operación solo puede usar lo que ya existe en el ESQUEMA ACTUAL o lo que crean las operaciones anteriores del plan. Crea siempre primero la entidad y luego sus campos y relaciones.
- No repitas nombres de entidad, tabla, campo, columna o relación que ya existan. Las tablas listadas en `reservedTables` del esquema son del sistema y no se pueden usar como `table` ni como `viaTable`. Una relación crea además el campo `{belongsToName}Id`.
- Un campo `nullable: false` necesita `default`. El tipo `text` no admite `default` ni `nullable: false`.
- `linkTemplate` solo con `type: link` (y es obligatorio ahí). `datePrecision` solo con `date`. `validationPattern` solo con `string` o `text`. `extraColumns` solo con `actions`.
- `addEnumValue` solo sobre campos `enum`, sin repetir `value`. Un campo `enum` usa valores fijos o una entidad fuente, no ambos.
- Si `baseCurrencyConfigured` es false en el esquema, un campo Moneda no calculará su valor convertido hasta que alguien configure la moneda base: anótalo en `supuestos`.
- Una fórmula nueva debe conservar las líneas que ya tenga la entidad; el cálculo de un `…Convertido` de moneda vive en el propio campo y no se escribe aquí; cada línea es `campo: expresión` sobre campos de la misma entidad.
- Todo campo que nombres en `columns` o `rows` debe existir en la entidad en ese punto del plan.
- `addEntityToModule` exige que el plan declare `modulo`, que la entidad ya exista en ese punto y que no se repita.
