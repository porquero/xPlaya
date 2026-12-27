# Fórmulas: guía de referencia

Esta guía es para quien configura fórmulas desde la pantalla
**Schema → (elegir entidad) → Fórmulas**, no un documento de ingeniería
(para eso están los `docs/19` y `docs/53` del repo, que cuentan cómo se
construyó el motor).

## Cómo está armado

Una entidad tiene **un solo script de fórmula**, que corre tanto al crear
un registro como al guardarlo. El script es una lista de líneas, una por
campo:

```
campo: expresión
```

Reglas del formato:

- Las líneas vacías y las que empiezan con `#` se ignoran (sirven como
  comentario).
- Cada línea necesita el `:` separando el nombre del campo de la
  expresión; si falta, o si falta alguno de los dos lados, da error al
  guardar.
- Un mismo campo no puede aparecer dos veces en el script.
- Las líneas se evalúan **de arriba hacia abajo**, y cada una puede usar
  el resultado de las que vinieron antes. Por ejemplo, si una línea
  calcula `subtotal` y la siguiente usa `subtotal` en su expresión, toma
  el valor recién calculado, no el que tenía el registro antes de
  guardar.
- En la expresión solo puedes nombrar campos que existan de verdad en esa
  misma entidad (los que no son internos del sistema). Cualquier otro
  nombre da error de "variable no válida" al guardar — no hay forma de
  inventar una variable suelta.

## Operadores disponibles

El motor es el lenguaje de expresiones de Symfony, así que además de las
funciones propias (más abajo) tienes disponibles los operadores
estándar:

- **Concatenar texto**: `~` (no es `+` ni `.`)
- **Aritméticos**: `+` `-` `*` `/` `%` (resto) `**` (potencia)
- **Comparación**: `==` `===` (idéntico, compara también el tipo) `!=`
  `!==` `<` `>` `<=` `>=`
- **Lógicos**: `and` / `or` / `not` (también sirven `&&` `||` `!`)
- **Condicional (ternario)**: `condición ? valorSiVerdadero : valorSiFalso`
  — también existe la forma corta `valor ?: 'default'` (da `valor` si no
  es "falsy", si no da `'default'`)
- **Coalesce**: `a ?? b` → da `a` si no es `null`, si no da `b` (ver la
  advertencia más abajo sobre `related()`)
- **Acceso seguro**: `objeto?.propiedad` → da `null` si `objeto` es
  `null`. Aplica solo a objetos; `related()` devuelve un arreglo, así que
  con él se usa el condicional explícito de la sección `related()`.
- **Pertenencia**: `in` / `not in`
- **Rango numérico**: `numero in 1..10` (¿está entre 1 y 10?)
- **Texto**: `matches` (coincide con una expresión regular), `contains`,
  `starts with`, `ends with`
- **Bit a bit**: `&` `|` `^` (uso infrecuente en una fórmula de negocio,
  pero disponibles)
- **Acceso a datos de `related()`**: solo `['clave']`. La forma `.clave`
  falla sobre el resultado de `related()` (es un arreglo, no un objeto) y
  da el error `Unable to get property "clave" of non-object`.

### Ejemplos de concatenación

```
nombreCompleto: firstName ~ ' ' ~ lastName
```

```
etiqueta: codigo ~ ' - ' ~ upper(nombre)
```

### Ejemplos algebraicos

```
montoConImpuesto: monto * 1.19
```

```
descuentoAplicado: round(monto * 0.1, 2)
```

```
porcentajeAvance: round(tareasCompletadas / tareasTotales * 100, 1)
```

### Ejemplos con condicional

```
estadoVencimiento: diasVencido > 30 ? 'Crítico' : (diasVencido > 0 ? 'Vencido' : 'Al día')
```

```
descripcionFinal: coalesce(descripcionManual, descripcionAutomatica, 'Sin descripción')
```

### Ejemplo con texto (`matches`, `starts with`)

```
emailValido: email matches '/^[^@]+@[^@]+\.[^@]+$/' ? 'sí' : 'no'
```

```
esCorporativo: correo ends with '@playa.cl'
```

## Funciones disponibles

| Función | Qué hace |
|---|---|
| `upper(texto)` | pasa a mayúsculas |
| `lower(texto)` | pasa a minúsculas |
| `trim(texto)` | saca espacios al principio y al final |
| `round(numero, decimales)` | redondea (`decimales` es opcional, por default 0) |
| `abs(numero)` | valor absoluto |
| `coalesce(a, b, c, ...)` | el primer valor que no sea nulo ni vacío |
| `left(texto, n)` | los primeros `n` caracteres: `left('Ñandú', 3)` da `Ñan` |
| `substr(texto, inicio, largo)` | subcadena, con `inicio` desde 0: `substr('Engrase', 3, 3)` da `ras` |
| `word(texto, n)` | la palabra número `n`, desde 1, separando por espacios: `word('Cambio de aceite', 2)` da `de` |
| `len(texto)` | largo del texto: `len('Ñandú')` da `5` |
| `replace(texto, buscar, reemplazo)` | reemplazo literal, nunca una expresión regular: `replace('a-b', '-', '')` da `ab` |
| `alnum(texto)` | solo letras y dígitos, sin tildes, espacios ni símbolos: `alnum('Ñandú-Ú 1/2')` da `NanduU12` |
| `now()` | fecha y hora actual, formato `2026-10-03 14:30:00` |
| `addMinutes(fecha, n)` / `addHours(fecha, n)` | la fecha con `n` minutos u horas más (`n` negativo resta): `addMinutes(creadaAt, 30)` da el plazo de 30 minutos |
| `addDays(fecha, n)` | la fecha con `n` días más; una fecha sola sigue siendo fecha, una con hora conserva la hora |
| `diffMinutes(desde, hasta)` | minutos enteros de `desde` a `hasta`, negativo si `hasta` es anterior: `diffMinutes(creadaAt, atendidaAt)` es el tiempo de respuesta |
| `diffDays(desde, hasta)` | días de calendario entre dos fechas, sin mirar la hora |
| `related(nombre)` | trae un valor de un registro relacionado (ver abajo) |

### Funciones de fecha

Las cinco funciones de fecha tampoco lanzan error: si una fecha está vacía o no
se puede leer, el resultado queda vacío. Reciben y devuelven el formato de la
base (`2026-03-01` o `2026-03-01 10:30:00`) y usan la zona horaria del
servidor, la misma de `now()`. Sirven en fórmulas y en las condiciones de las
reglas; por ejemplo, `venceAt: addMinutes(creadaAt, 30)` fija un plazo y
`atrasada: atendidaAt != null and diffMinutes(venceAt, atendidaAt) > 0` marca
si se pasó. Para el promedio de un tiempo de respuesta en un informe, usa la
medida «Promedio de minutos entre dos fechas».

### Funciones de texto

Las seis funciones de texto (`left`, `substr`, `word`, `len`, `replace`, `alnum`)
no lanzan error: con un valor vacío, o un número negativo o que no es
número, devuelven texto vacío (`len` devuelve 0). Un campo opcional sin valor
es el estado normal de un registro nuevo. `substr` y `replace` devuelven
como máximo 10 000 caracteres. `alnum` necesita la extensión `intl` o
`iconv` de PHP en el servidor.

Tres cosas a tener presentes al armar códigos (SKU, iniciales, referencias):

- **La fórmula corre al crear y en cada guardado**, así que recalcula el código
  cada vez. Para conservar un valor ya escrito, envuélvela en `coalesce(campo, …)`.
- **Un campo Lista aporta su código guardado, no su etiqueta**: `left(marca, 3)`
  toma las tres primeras letras del código (`mobil` da `mob`), no del texto que ve
  la persona.
- **No hay garantía de unicidad**: dos registros pueden obtener el mismo código.

Una fórmula puede ocupar varias líneas: cada entrada empieza con `campo:` y la expresión continúa en las líneas siguientes mientras haya paréntesis abiertos o la línea no abra un campo nuevo.

```
sku: coalesce(sku, upper(alnum(left(word(name,1),3)) ~ '-' ~ alnum(left(marca,3)) ~ '-' ~ alnum(left(seVendePor,3))))
```

Con nombre `Filtro de aceite`, marca `stp` y se vende por `unidad`, da `FIL-STP-UNI`.

No hay más funciones que estas — en particular, no hay PHP libre ni forma
de ejecutar código arbitrario: es una decisión de seguridad a propósito,
porque quien administra el Schema ya tiene permisos elevados.

### Funciones para botones de acción

| Función | Qué hace |
|---|---|
| `chosenAction(campo)` | código del botón pulsado; vacío mientras no hay respuesta |
| `actionCell(campo, 'codigo', 'columna')` | lee una columna de un botón |

### Funciones que solo sirven fuera de la fórmula de la entidad

En la fórmula de la entidad dan error al guardar.

| Función | Dónde | Qué hace |
|---|---|---|
| `lookup('Entidad', {campo: valor})` | valor por defecto de un campo y reglas automáticas | el registro más reciente que cumple los filtros, o `null`; con un tercer argumento devuelve solo ese campo |
| `currentUser()` | valor por defecto de un campo | id de quien está guardando |
| `previous('campo')` | reglas automáticas | valor antes de este guardado |
| `target('campo')` | reglas automáticas | dato del registro que disparó la regla |
| `created['nombre']` | reglas automáticas | id de un registro creado antes por la misma regla |

## `related()`: leer datos de otro registro

`related()` sirve para traer un dato de un registro **relacionado**, no
del registro que se está guardando. Tiene dos formas de uso, según qué
tipo de vínculo sea:

### 1. Una relación real (belongsTo o linkParent)

Si la entidad tiene una relación declarada — por ejemplo un contacto que
pertenece a una empresa — se llama `related('nombreDeLaRelación')`,
usando el nombre de la relación (no el de la columna):

```
nombreEmpresa: related('empresa') ? related('empresa')['razonSocial'] : null
```

Importante: solo se pueden leer relaciones **belongsTo** y **linkParent**
(las que viven como una columna en el propio registro, tipo "este
contacto apunta a esa empresa"). Las relaciones inversas — hasMany,
muchos a muchos, hijos polimórficos — no se pueden leer desde una
fórmula, porque no hay una única columna de la que partir. Si lo
intentas, da error al guardar.

### 2. Un campo "Lista con entidad fuente" (catálogos chicos, como Moneda)

Si el campo es de tipo catálogo con entidad fuente (el que se usa para
listas chicas tipo Moneda, en vez del buscador modal), se llama
`related('nombreDelCampo')` — ahí el nombre que se pasa es el del **campo
mismo**, no el de una relación:

```
montoConvertido: related('montoMonedaId') ? monto * related('montoMonedaId')['tasaConversion'] : null
```

Este es, de hecho, el ejemplo real que usa el campo tipo Moneda del
sistema para convertir un monto a la tasa de la moneda elegida.

### Combinar dos relaciones en una línea

```
name: (related('cliente') and related('vehiculo')) ? related('cliente')['name'] ~ ' x ' ~ related('vehiculo')['name'] : null
```

`'name'` es el nombre lógico del campo en la entidad destino (Cliente,
Vehículo). Si alguno de los dos aún no está seleccionado, el campo queda
en `null` en vez de abortar el guardado.

### La advertencia importante: `??` no alcanza con `related()`

`related()` devuelve `null` cuando todavía no hay nada seleccionado. La
tentación natural es escribir:

```
montoConvertido: monto * (related('montoMonedaId')['tasaConversion'] ?? 0)
```

**Esto puede fallar** cuando el `['clave']` está metido adentro de una
cuenta más grande (acá, dentro de una multiplicación): el `??` del
lenguaje de expresiones solo "sabe" protegerte de un `null` cuando el
acceso `['clave']` es *directamente* todo el lado izquierdo del `??`, no
cuando está un nivel más adentro. La forma que sí funciona siempre es el
condicional explícito, llamando `related()` dos veces — una para
preguntar, otra para usar el valor:

```
montoConvertido: related('montoMonedaId') ? monto * related('montoMonedaId')['tasaConversion'] : null
```

Usa siempre este patrón (`related(x) ? ... related(x) ... : null`) en
vez de `??` cuando el resultado de `related()` participa de una cuenta
más grande.

### Otros detalles de `related()`

- Si no hay nada seleccionado todavía, devuelve `null` (no es un error).
- Si el registro relacionado fue borrado o ya no existe, también
  devuelve `null`.
- Lee siempre con acceso completo, sin importar los permisos de quien
  está creando o editando el registro — el resultado de la fórmula no
  puede depender de quién la dispara, igual que un trigger de base de
  datos. Aun así, nunca puede leer un campo marcado como interno del
  sistema (por ejemplo una contraseña), esa barrera no se salta nunca.

## Recalcular fórmulas en registros que ya existen

Si agregas o cambias una fórmula después de que ya había registros
cargados, esos registros no se actualizan solos. Para eso está la acción
masiva **"Ejecutar fórmula"** en el listado de la entidad: marca los
registros, elige la acción, y recalcula los campos derivados de cada uno
sin tocar el resto de sus datos. Solo aparece si la entidad tiene una
fórmula configurada y tienes permiso de edición.

## Dónde mirar si esto no alcanza

- `docs/19-campos-calculados.md` — diseño original del motor.
- `docs/53-formula-unica-al-crear-y-guardar.md` — por qué hoy es un solo
  script (y no uno "al crear" y otro "al guardar", como al principio).
- `docs/54-ejecutar-formula-en-bloque.md` — la acción masiva mencionada
  arriba.
