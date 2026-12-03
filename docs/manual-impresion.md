# Manual: plantillas de impresión

Una plantilla convierte un registro en un PDF (comprobante, ficha, orden). Se
administran en **Administración → Plantillas de impresión**. Cada entidad puede
tener varias; en el detalle de un registro aparece el botón **Imprimir** (uno
directo si hay una sola plantilla activa, un menú si hay varias).

Quién puede imprimir: el rol necesita el permiso global **Imprimir registros
(PDF)** (`/admin/permissions/roles/{rol}`, "Permisos globales") y poder leer el
registro. Nadie lo tiene por defecto. La plantilla solo ve lo que el usuario que
imprime puede ver: un campo que su rol no puede leer sale vacío.

## Las tres partes

- **Cabecera**: se repite arriba de cada página. Su alto (mm) se reserva aparte.
- **Cuerpo** (obligatorio): el contenido, que fluye de una página a otra.
- **Pie de página**: se repite abajo de cada página.

Cada parte es HTML simple con variables. Además se elige papel (A4, Carta, Legal),
orientación, el alto de la cabecera y del pie, y un nombre de archivo opcional
(también admite variables: `venta-{{ registro.folio }}`).

## Variables

| Quiero imprimir | Escribo |
|---|---|
| Un campo del registro | `{{ registro.total }}` |
| Un campo de una relación a uno (cliente) | `{{ registro.cliente.name }}` |
| Un campo de una relación de una relación | `{{ registro.cliente.ciudad.name }}` |
| El identificador del registro | `{{ registro.id }}` |
| La fecha y hora de la impresión / el usuario | `{{ sistema.ahora }}` / `{{ sistema.usuario }}` |

Los nombres son los **nombres lógicos** de campos y relaciones (el panel
"Variables" del formulario los lista con su etiqueta). Un campo Lista imprime la
etiqueta del valor; el valor guardado está en `registro.raw.campo`.

Si escribes un nombre que no existe (`registro.totl`), la plantilla se guarda
igual, pero se muestra un aviso amarillo con los nombres sospechosos: saldrían
vacíos al imprimir.

## Recorrer varios registros

```
<table width="100%">
{% for l in registro.lineas %}
  <tr>
    <td>{{ l.producto.name }}</td>
    <td align="right">{{ l.cantidad|number(0) }}</td>
    <td align="right">{{ l.subtotal|money }}</td>
  </tr>
{% endfor %}
</table>
<p>Total: {{ registro.lineas|sumBy('subtotal')|money }}</p>
```

Las líneas salen en el orden en que se crearon. Dentro del `for` puedes usar
`{{ loop.index }}` para numerar. Para mostrar algo solo si se cumple una
condición: `{% if registro.estado == 'Pagada' %}PAGADO{% endif %}`; para listas
vacías, `{% if registro.lineas|length == 0 %}Sin líneas{% endif %}`.

Límites por impresión: hasta 3 niveles de relaciones y 500 registros
relacionados en total. Si se superan, el PDF no se genera y se explica por qué.

## Formatos

El formato se decide en cada plantilla; no depende de la configuración general.

**Números**

| Filtro | Ejemplo | Resultado |
|---|---|---|
| `number(decimales, decimal, miles)` | `{{ 1234.5\|number(2) }}` | `1.234,50` |
| | `{{ 1234.5\|number(2, '.', ',') }}` | `1,234.50` |
| `money(decimales, símbolo)` | `{{ 1234\|money }}` / `{{ 10\|money(2, 'US$ ') }}` | `$1.234` / `US$ 10,00` |
| `percent(decimales)` | `{{ 12.5\|percent(1) }}` | `12,5%` |
| `padLeft(largo, relleno)` | `{{ 123\|padLeft(6) }}` | `000123` |
| `enPalabras(singular, plural)` | `{{ 1234\|enPalabras('peso', 'pesos') }}` | `mil doscientos treinta y cuatro pesos` |
| `round`, `abs` | | |

`enPalabras` redondea a entero; llega hasta 999.999.999.999. Concuerda: `1` →
"un peso", `21` → "veintiún pesos", `1000000` → "un millón de pesos". Si el
plural no es el singular más una "s" (por ejemplo `dólar`), indícalo como segundo
argumento. Un valor vacío o que no es número se imprime vacío.

**Fechas** (formato de PHP): `{{ registro.fecha|fecha('d-m-Y') }}`,
`hora('H:i')`, `fechaHora('d-m-Y H:i')`. Sin argumento: `d-m-Y`, `H:i`,
`d-m-Y H:i`. Un valor que no se puede leer como fecha se imprime tal cual.

**Texto**: `upper`, `lower`, `title` (cada palabra con mayúscula), `capitalize`
(solo la primera letra), `trim`, `left(n)`, `right(n)`, `substr(inicio, largo)`,
`word(n)`, `truncate(n, '…')`, `replace('a', 'b')`, `alnum` (solo letras y
números, sin tildes: útil para nombres de archivo). Son las mismas funciones de
texto que usan las fórmulas.

**Listas**: `sumBy('campo')`, `length`, `first`, `last`, `join(', ')`, `sort`.

**Otros**: `default('—')` (valor de respaldo cuando el campo está vacío).

## Numeración de páginas

En el pie (o la cabecera):

```
Página <span class="xp-page-number"></span> de <span class="xp-page-count"></span>
```

El total de páginas se calcula al generar el PDF.

## Logo

No hay un ajuste global de logo: se incrusta en la cabecera (o el cuerpo) de cada
plantilla como imagen `data:` —las imágenes de internet no se cargan, a propósito—:

```
<img src="data:image/png;base64,iVBORw0KGgo..." height="40">
```

Convierte el archivo a base64 con cualquier herramienta y pega el resultado
completo. Usa una imagen pequeña (unas decenas de KB): la plantilla admite hasta
200.000 caracteres por parte.

## Qué no se puede

Para que un texto escrito en una plantilla nunca pueda ejecutar nada en el
servidor, las plantillas usan un subconjunto cerrado de Twig: solo `for`, `if` y
`set`; no hay `include`, `extends`, `macro`, funciones ni llamadas a métodos, y
todo valor se escapa (un dato con `<script>` se imprime como texto). El editor
rechaza al guardar lo que no está permitido y explica cuál parte y qué línea.

Tampoco existe todavía imprimir varios registros en un solo PDF desde el
listado.

## Con Setup IA

Un plan puede crear plantillas con la operación `definePrintTemplate`
(`entity`, `name`, `body`, y opcionalmente `header`, `footer`, `paperSize`,
`orientation`, `fileName`). Quedan con alto de cabecera 25 mm y de pie 20 mm, sin
logo; se ajustan después en la pantalla de la plantilla.
