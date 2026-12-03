# 98 — Impresión de registros con plantillas (PDF)

Estado: **fases 0 a 3 implementadas.** Decisiones al final; ver "Estado".

Un administrador define, por entidad, una o más plantillas de impresión. En el
detalle de un registro, el usuario elige una plantilla y descarga/ve el PDF.
El PDF lo genera Dompdf (pedido de Cristian).

## Qué se pidió

1. Plantillas configurables en administración, **varias por entidad**.
2. Imprimir campos del registro y de **entidades relacionadas**: una foránea
   única (`cliente.name`) o **recorrer varias** (líneas de una cotización).
3. Funciones de formato: números (decimales, separador de miles) y textos
   (mayúsculas, cortar), entre otras.

## Decisiones de diseño

### 1. Lenguaje de plantilla: Twig en modo sandbox

Una plantilla es HTML + Twig. Twig ya es dependencia del motor, trae `for`/`if`
y filtros, y su `SandboxExtension` es exactamente la frontera de seguridad que
`ComputedFieldFunctions` ya aplica a las fórmulas: **una lista cerrada** de
tags, filtros y funciones; lo que no está registrado no existe.

Contrapunto: reutilizar ExpressionLanguage daría un solo lenguaje en todo el
motor, pero no tiene bucles ni maquetación; habría que inventar un mini-Twig
encima. Se descarta.

Política del sandbox:

- Tags: `for`, `if`, `set`. Nada de `include`, `extends`, `import`, `use`, `macro`.
- Funciones: ninguna de Twig (`attribute`, `constant`, `dump`, `range`… fuera).
- Filtros: los de formato propios (abajo) + `default`, `join`, `length`,
  `first`, `last`, `sort`, `slice`, `escape`, `nl2br`. **Sin `raw`**: un valor
  tecleado por un usuario nunca debe poder inyectar HTML en el documento.
- Autoescape HTML activo. El HTML de la plantilla es de confianza (solo lo
  edita `ROLE_ADMIN`); los valores de los registros no.
- Un guardado de plantilla compila contra el sandbox; un error de sintaxis o una
  construcción prohibida se rechaza al guardar, no al imprimir.

### 2. Datos de la plantilla: el actor manda

Imprimir exige dos cosas: el **permiso global de rol `print`** (nuevo, ver
abajo) y poder leer el registro. Todo dato sale de `DataAccess` con el **actor
que imprime** (regla 1). Eso da,
sin código nuevo de permisos: enmascarado por fila y campo (regla 2), alcance
own/team, y un registro fuera de alcance responde 404. Imprimir nunca da más
visibilidad que la pantalla.

Variables disponibles:

| Variable | Contenido |
|---|---|
| `registro` | el registro: campos legibles por el actor, por nombre lógico (camelCase) |
| `registro.estado` | en un campo Lista, la **etiqueta** (no el código); el código está en `registro.raw.estado` |
| `registro.cliente` | relación `BelongsTo`/`HasOne`: el registro relacionado, con la misma forma y los mismos permisos |
| `registro.lineas` | relación `HasMany`/`ManyToMany`: colección para recorrer con `for` |
| `sistema` | `ahora`, `usuario` (nombre de quien imprime), `monedaBase`, `entidad` (etiqueta) |

Relaciones **perezosas**: se consultan solo si la plantilla las usa. Topes por
impresión para que una plantilla mal escrita no tumbe el servidor:
profundidad máxima 3 (`registro.cliente.pais.region`), 500 filas relacionadas
en total, caché por `(entidad, id)` dentro del mismo render (evita el N+1 de
mostrar el mismo cliente en cada línea). Pasado un tope, falla con un mensaje
claro, nunca imprime un documento incompleto en silencio.

Un campo/relación que el actor no puede leer, o que fue borrado, **se imprime
vacío** (misma degradación que el resto de la UI), y al guardar la plantilla se
avisa (sin bloquear) de nombres que no existen en la entidad.

Ejemplo:

```twig
<h1>Cotización {{ registro.folio }}</h1>
<p>Cliente: {{ registro.cliente.name|upper }} — {{ registro.cliente.rut }}</p>
<table>
  {% for l in registro.lineas %}
    <tr>
      <td>{{ l.producto.name|truncate(40) }}</td>
      <td>{{ l.cantidad|number(0) }}</td>
      <td>{{ l.subtotal|money }}</td>
    </tr>
  {% endfor %}
</table>
<p>Total: {{ registro.lineas|sumBy('subtotal')|money }}</p>
```

### 3. Filtros de formato

Las reglas de los textos son **las mismas** que las de las fórmulas (vacío o
inválido → `''`, tope de 10 000 caracteres, multibyte). Para no tener dos
implementaciones, la lógica de `left`/`substr`/`word`/`len`/`replace`/`alnum`
sale de los cierres de `ComputedFieldFunctions` a una clase PHP pura
(`Access/Text/TextOps`) que usan las dos; los tests de texto existentes pasan a
cubrirla.

| Grupo | Filtros |
|---|---|
| Números | `number(decimales=0)` con separador de miles y decimal; `money(decimales=0)` con símbolo de la moneda; `percent(decimales=0)`; `round`; `padLeft(largo, relleno)` (folios `000123`) |
| Texto | `upper`, `lower`, `title`, `capitalize`, `trim`, `left(n)`, `right(n)`, `substr(inicio, largo)`, `word(n)`, `truncate(n, '…')`, `replace(a, b)`, `alnum` |
| Fechas | `fecha`, `hora`, `fechaHora` — por defecto con el formato global de `/admin/settings`; admiten un formato explícito |
| Colecciones | `sumBy('campo')`, `countBy`, y los filtros de Twig permitidos |

Un valor nulo o no numérico en un filtro numérico da cadena vacía, no una
excepción: un campo opcional sin dato es el estado normal de un registro.

Los separadores **no dependen de ningún ajuste global** (decisión de Cristian:
el formato se decide en cada plantilla, según el caso). Cada filtro los recibe
como argumento: `|number(2, ',', '.')` = decimales, separador decimal,
separador de miles. Sin argumentos usa miles `.` y decimal `,`, fijos en el
código; no hay columna nueva en `xplaya_system_setting`.

Fase posterior, no pedida: `enPalabras` (monto en letras, habitual en documentos
chilenos).

### 3b. Permiso `print`

`GlobalPermission::Print` nuevo, aplicado (`isEnforced()` = true), mismo patrón
que `export`. Se activa por rol desde `/admin/permissions/roles/{role}`; **el
seed no se lo da a ningún rol** (ni a Administrator), igual que `export`.
Sin él: el botón "Imprimir" no se muestra y el endpoint responde 403
(`AccessDeniedException` de Symfony). Con él, además hace falta leer el
registro (404 si no). Sin cambio de esquema: `role_permission_global` ya
guarda cualquier permiso del catálogo. Se documenta en docs/09 (tabla
"Aplicado hoy"). La vista previa de administración exige `ROLE_ADMIN`, no
`print`, pero igual lee con los permisos de quien la pide.

### 4. Tabla y metadatos

`xplaya_print_template` (nombre vía `TableNaming::physical('print_template')`,
sin llaves foráneas, borrado lógico):

| Columna | Uso |
|---|---|
| `id` | VARCHAR(24) |
| `entity_name` | entidad a la que pertenece |
| `name` | nombre visible en el menú "Imprimir" (único por entidad entre las no borradas) |
| `header_html` | MEDIUMTEXT NULL, cabecera: se repite en cada página |
| `body` | MEDIUMTEXT, el cuerpo (HTML+Twig) |
| `footer_html` | MEDIUMTEXT NULL, pie de página: se repite en cada página |
| `paper_size` | `A4`, `Letter`, `Legal` |
| `orientation` | `portrait`, `landscape` |
| `file_name_pattern` | NULL o expresión Twig corta (`cotizacion-{{ registro.folio }}`), saneada a `[A-Za-z0-9._-]` |
| `sort_order`, `is_active` | orden y apagado sin borrar |
| `created_at`, `modified_at`, `deleted` | estándar |

No es una entidad del motor: no necesita ACL por fila ni layouts; es
configuración de administración como `xplaya_automation_rule`. Un cambio en una
plantilla no invalida `cache.app` (el catálogo de esquema no la incluye).

Migración: `database/migraciones/98-impresion-de-registros.sql` (`CREATE TABLE`
+ la fila de menú "Plantillas de impresión"), y `database/schema.sql` con la
forma final. Regla 15.

### 5. Dompdf

- `dompdf/dompdf ^3` en `packages/xplaya-core/composer.json`. Solo se usa desde
  `Infrastructure/Pdf/DompdfRenderer`, detrás de `Access/Contract/PdfRendererInterface`
  (`render(string $html, PdfOptions): string`). Nada en `Access/`/`Admin/` lo importa.
- Opciones fijas: `isPhpEnabled=false`, `isRemoteEnabled=false` (un `<img src="http://…">`
  en una plantilla sería una vía de SSRF), `chroot` al directorio de activos de
  impresión, fuente por defecto **DejaVu Sans** (acentos y ñ sin sorpresas),
  directorio de caché de fuentes bajo `var/`.
- Imágenes (logo): como `data:` URI, incrustadas en la cabecera o el cuerpo de
  cada plantilla; no hay ajuste global de logo.
- Una plantilla tiene **tres partes**: cabecera, cuerpo y pie. El renderer arma
  un solo documento: cabecera y pie como bloques `position: fixed` (se repiten
  en cada página), el cuerpo en el flujo normal, con márgenes de página que
  reservan su espacio. Numeración con `content: counter(page)` y
  `counter(pages)` en CSS, sin habilitar PHP. Las tres partes comparten las
  mismas variables y el mismo sandbox; el alto lo fija la propia plantilla
  (CSS), y la vista previa muestra si el cuerpo pisa la cabecera o el pie.
- Dompdf es **LGPL-2.1**: usado como librería de Composer sin modificar, y el
  proyecto lo declara en su aviso de licencias de terceros. Verificar que
  encaje con la licencia del repositorio antes de publicar.
- Límite de memoria/tiempo: el endpoint sube el límite de memoria de forma
  acotada y falla con 503 claro si el render lo excede, sin dejar un PDF cortado.

## Estructura (dónde va cada cosa)

| Pieza | Ubicación |
|---|---|
| Interfaces: `PrintTemplateGatewayInterface`, `PdfRendererInterface`, `PrintTemplateRendererInterface` | `Access/Contract/` |
| Árbol de datos de la plantilla (`PrintRecord`, `PrintCollection`, topes, caché por render) | `Access/Print/` — PHP puro, habla con `DataAccessInterface` |
| Filtros de formato y `TextOps` | `Access/Print/PrintFormatter.php`, `Access/Text/TextOps.php` |
| Gateway SQL | `Infrastructure/Persistence/PdoPrintTemplateGateway.php` + entrada en `ConnectionIsolationPass::ALLOWED` |
| Twig sandbox (política, registro de filtros) | `Infrastructure/Print/TwigPrintTemplateRenderer.php` |
| Dompdf | `Infrastructure/Pdf/DompdfRenderer.php` |
| Validación y CRUD de plantillas | `Admin/PrintTemplateAdministrator.php` (sin Symfony) |
| Pantallas de administración | `Http/Controller/PrintTemplate*Controller.php`, `Resources/views/admin/print_templates/` |
| Endpoint de impresión | `Http/Controller/EntityPrintController.php` — `GET /entities/{type}/{id}/print/{templateId}` |
| Botón "Imprimir" | `entity/detail.html.twig` (dropdown si hay más de una plantilla; oculto si no hay ninguna) |

`deptrac` ya cubre las fronteras: Twig y Dompdf quedan en `Infrastructure`,
Symfony fuera de `Access/Admin`.

## Pantallas

**Administración → Plantillas de impresión** (`/admin/print-templates`,
`ROLE_ADMIN`): lista agrupada por entidad, con filtro rápido y apagado/borrado.
Formulario: nombre, entidad (fija una vez creada), papel, orientación, patrón de
nombre de archivo y tres `<textarea>` monoespaciados: **Cabecera**, **Cuerpo**
y **Pie de página**. A un costado,
panel con **las variables reales de esa entidad** (campos con su etiqueta,
relaciones marcadas como "una" o "varias" con sus campos) y la lista de filtros
con un ejemplo cada uno. "Insertar plantilla base" arma una tabla con todos los
campos para no partir de una página en blanco. **Vista previa**: elige un
registro y abre el PDF, con los permisos del administrador que lo pide.

**Detalle de un registro**: botón "Imprimir" en `page_actions`; con una sola
plantilla activa imprime directo, con varias abre un menú (menos clics). Abre el
PDF en línea en pestaña nueva (`?download=1` fuerza descarga).

## Estado

**Fases 0 a 3 implementadas y verificadas** (suite completa, deptrac,
`lint:container`, `lint:twig` y navegador). Manual para quien escribe plantillas:
`docs/manual-impresion.md`.

Fase 3 (lo que se agregó después del núcleo):

- Filtro `enPalabras('peso', 'pesos')`: el monto en letras (cheques, comprobantes),
  con concordancia ("un peso", "veintiún pesos", "un millón de pesos").
- **Total de páginas**: Dompdf no cuenta páginas en CSS (`counter(pages)` da 0),
  así que `DompdfRenderer` renderiza una primera vez, cuenta las páginas y
  vuelve a renderizar con el número ya escrito donde la plantilla puso
  `<span class="xp-page-count"></span>`. El número de página sigue siendo un
  contador CSS (`xp-page-number`). Solo hay segunda pasada si la plantilla
  pide el total.
- Aviso de nombres desconocidos: al guardar, `PrintNameChecker` busca
  `registro.x` (y la variable de cada `for`) que no sean campo ni relación de
  la entidad y avisa con un mensaje amarillo; la plantilla se guarda igual.
- Operación de Setup IA `definePrintTemplate` (validación V18, mismo sandbox) y
  su sección en `prompt-contexto.md`.
- Las líneas de una colección salen en el orden de creación (`createdAt`
  ascendente), no lo más reciente primero.

Diferencias respecto del plan original:

- Las fechas (`fecha`, `hora`, `fechaHora`) usan un formato explícito del filtro
  (por defecto `d-m-Y`, `H:i`, `d-m-Y H:i`), no el formato global de
  `/admin/settings`: el formato se decide en cada plantilla, igual que el de los
  números.
- `countBy` se descartó (`length` de Twig ya cuenta una colección).
- Alturas de cabecera y pie: columnas `header_height`/`footer_height` en mm
  (por defecto 25 y 20), reservadas en los márgenes de página.
- El tope de profundidad depende de la ruta: la caché de registros por
  impresión conserva la profundidad con que se cargó cada uno.
- El SQL está en `database/migraciones/98-impresion-de-registros.sql`.
- `definePrintTemplate` no admite alturas de cabecera/pie ni logo (quedan en
  25/20 mm y sin logo; se ajustan a mano).

## Fases

0. **Prueba técnica** (corta, antes de comprometerse): Dompdf sobre PHP 8.5 en
   Windows y en el servidor de pruebas (acentos, tablas largas con salto de
   página, caché de fuentes); confirmar que el acceso `registro.campo` sobre
   objetos con `ArrayAccess` pasa por la política del sandbox como se espera.
1. **Núcleo**: migración, gateway, administrador, CRUD básico con cabecera/
   cuerpo/pie, permiso `print`, renderer Twig + Dompdf, árbol de datos con
   campos propios y `BelongsTo`/`HasOne`, filtros de número y texto,
   `EntityPrintController`, botón en el detalle.
2. **Colecciones y ayudas**: `HasMany`/`ManyToMany`, `sumBy`/`countBy`, topes,
   panel de variables, plantilla base, vista previa, aviso de nombres
   desconocidos.
3. **Pulido**: numeración de páginas, `enPalabras`, operación de
   Setup IA (`definePrintTemplate`) con actualización de `prompt-contexto.md`,
   manual `docs/manual-impresion.md`, fila en la tabla "Dónde va cada cosa" de
   `CLAUDE.md`.

## Pruebas

- Unitarias (sin base): cada filtro (valores nulos, vacíos, no numéricos,
  multibyte, redondeo y miles); `TextOps` compartido con las fórmulas;
  política del sandbox (rechaza `include`, `raw`, `attribute`, `constant`,
  `_self`); árbol de datos con un `DataAccess` falso (topes de profundidad y de
  filas, caché por `(entidad, id)`, campo ilegible → vacío).
- Integración: el actor sin lectura recibe 404; un campo enmascarado para ese
  rol no aparece en el HTML; una relación hija fuera de alcance imprime lista
  vacía; varias plantillas por entidad; borrado lógico; nombre duplicado
  rechazado; el binario empieza con `%PDF`.
- Navegador: botón con una y con varias plantillas, vista previa, PDF con
  acentos y una colección que ocupa más de una página.

## Fuera de alcance

Editor visual (WYSIWYG) y editor con resaltado de sintaxis (empezamos con
`<textarea>`); impresión masiva desde el listado (un PDF unido de N registros,
natural en una fase siguiente); envío por correo; guardar historial de PDF
generados; códigos de barras/QR; plantillas por rol; firma electrónica.

## Decisiones tomadas (Cristian)

1. Lenguaje: **Twig** en sandbox.
2. Permiso de impresión **global de rol** (`print`), en permisos de roles.
3. Formato de números **independiente de la configuración global**: se decide en cada plantilla.
4. Logo y diseño **por plantilla**; una plantilla tiene tres partes: cabecera, cuerpo y pie de página.

## Botones de registro en la edición de una entidad editable por defecto

Una entidad con `editableByDefault` nunca pasa por el detalle, así que "Imprimir" y "Eliminar" quedaban inalcanzables. Ahora la pantalla de edición los muestra (antes de "Guardar"), con las mismas reglas que el detalle: "Imprimir" exige el permiso global `print` y una plantilla activa (`Http/PrintMenu.php`), "Eliminar" exige poder borrar ese registro. No aparecen en el modal embebido de un registro relacionado ni en entidades no editables por defecto. Parcial compartido: `entity/_record_buttons.html.twig`.
