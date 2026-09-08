# 29 — Toolbar de página: separar sesión, búsqueda y acciones de entidad

Pedido de Cristian sobre el layout general (`_app_layout.html.twig`): el
botón "Nuevo" (o "Editar"/"Eliminar" en detalle) vivía en la misma fila
que el tema oscuro, el selector de idioma y "Cerrar sesión", los cuatro
apretados en el mismo `.btn-list` de la topbar. Pidió reordenar en tres
filas fijas — sesión arriba, búsqueda en medio, acciones de entidad
abajo — y que la decisión no fuera "iterar posiciones a ojo" sino aplicar
patrones de diseño reconocidos; señaló Atomic Design, Laws of UX y
patrones de UI estándar como marco de referencia a investigar.

## 1. El problema, en términos de las fuentes consultadas

- **Ley de Proximidad (Gestalt, una de las Laws of UX — lawsofux.com)**:
  "objetos cercanos entre sí tienden a percibirse como un grupo". Tema,
  idioma y cerrar sesión por un lado, y "Nuevo"/"Editar"/"Eliminar" por el
  otro, no tienen nada en común conceptualmente — los primeros son de LA
  SESIÓN, los segundos son de LA ENTIDAD que se está mirando — pero
  compartían el mismo `.btn-list`, la misma fila, el mismo espaciado.
  Proximidad visual sin relación real es exactamente la lectura errónea
  que esa ley predice.
- **Jakob's Law** ("los usuarios prefieren que tu sitio funcione como los
  demás sitios que ya conocen"): el software que Cristian ya opera a
  diario (EspoCRM y la mayoría de paneles admin/CRM) separa la franja de
  cuenta (arriba a la derecha, fija en toda pantalla) de la barra de
  acciones de la vista actual (debajo del título, cambia según la
  pantalla) — son dos partes de la interfaz con ciclos de vida distintos.
- **Hick's Law / Miller's Law**: más opciones juntas en una sola fila
  suben el tiempo de decisión y la carga de la memoria de trabajo. Una
  vista de detalle llegaba a mostrar Editar + Eliminar + tema + idioma +
  logout en una única fila — cinco controles de intención totalmente
  distinta, uno al lado del otro.
- **Fitts's Law**, reforzada por un hallazgo puntual de Nielsen Norman
  Group sobre "Proximity of Destructive and Confirmation Actions"
  (nngroup.com/articles/top-10-application-design-mistakes): NN/g
  documenta que juntar acciones de intención opuesta (ej. Guardar al lado
  de Descartar) sube el riesgo de click accidental. Acá el caso era
  parecido: "Eliminar" (acción destructiva, con confirmación) quedaba a
  centímetros de "Cerrar sesión" — dos acciones molestas de revertir, sin
  relación entre sí, en la misma fila.
- **Atomic Design** (Brad Frost, atomicdesign.bradfrost.com/chapter-2):
  pensar la fila de sesión y la fila de acciones como dos organismos
  separados — cada uno con una responsabilidad y una composición interna
  estables, reusable sin importar qué página los contiene — en vez de un
  solo organismo genérico "encabezado de página" mezclando ambas
  responsabilidades.

## 2. La solución

`_app_layout.html.twig` arma ahora tres filas, en el orden que Cristian
pidió:

1. **Fila de sesión** (sin cambios de contenido, solo de alcance): título
   de la página + tema + idioma + cerrar sesión. Fija en TODA pantalla —
   Jakob's Law pide justamente que no se mueva ni cambie de una pantalla a
   la otra.
2. **`{% block toolbar_search %}`** (bloque nuevo): el cuadro de búsqueda
   de listas (docs/12 §6, agregado hoy mismo), que hasta ahora vivía
   metido arriba de `content` en `entity/list.html.twig`. Por ahora solo
   esa plantilla lo define.
3. **`{% block page_actions %}`** (bloque existente — solo se movió de
   ubicación; las 4 plantillas que ya lo usaban no necesitaron ningún
   cambio): "Nuevo" en listas, "Editar"/"Eliminar" en detalle,
   "Fórmulas"/"Nueva relación"/"Agregar campo" en la administración de
   esquema.

Cada fila se omite por completo — sin dejar un `<div>` vacío ni un hueco
en blanco — cuando la plantilla hija no define ese bloque: `_app_layout`
captura el bloque con `{% set x %}{% block y %}{% endblock %}{% endset %}`
y solo dibuja el contenedor si `x|trim` no queda vacío. De las 12
plantillas que extienden este layout, 8 no tienen ni búsqueda ni acciones
de entidad (formularios, dashboard, administración del menú); antes esas
pantallas ya no mostraban nada ahí porque compartían el `.btn-list` con
tema/idioma/logout, que nunca queda vacío. Ahora que la fila es exclusiva
para esto, hacía falta este chequeo para no dejarles un `mb-3` de aire
donde no hay nada.

## 3. Ajuste post-verificación: el botón "Buscar" se caía a otra línea

Cristian probó en el navegador y el botón "Buscar" quedaba en una línea
aparte, debajo del campo, en vez de al lado. La causa: el formulario usaba
un `.row.g-2.align-items-center` con `.col.flex-fill` (el input) y
`.col-auto` (el botón) armado a mano - un grid de Bootstrap con
`flex-wrap: wrap` por defecto, que hace *wrap* apenas el ancho mínimo del
input más el del botón no entran en el ancho disponible. Reemplazado por
`.input-group` - el componente de Bootstrap hecho específicamente para
"campo + botón(es) en una sola línea, nunca hace wrap" - que además es el
mismo patrón que `entity/_form_fields.html.twig` ya usa para el picker de
relaciones (input oculto + `.form-control` + `.btn` como hijos directos de
un `.input-group`). Aplicar el patrón que el propio proyecto ya usa en
otro lado es Jakob's Law hacia adentro: consistencia entre pantallas de la
misma app, no solo con apps externas.

## 4. Qué NO cambió

- Ningún controlador ni la capa de acceso a datos — esto es 100% Twig.
- El nombre del bloque `page_actions` (evita tocar las 4 plantillas que ya
  lo usaban); solo cambió DÓNDE lo renderiza el layout.
- El estilo/clases de los botones dentro de cada bloque — se movieron de
  lugar, no de forma.

## 5. Fuentes

- Ley de Proximidad, Jakob's Law, Hick's Law, Miller's Law, Fitts's Law —
  lawsofux.com
- Atomic Design, Brad Frost — atomicdesign.bradfrost.com/chapter-2
- "Top 10 Application-Design Mistakes" (mistake #10, proximidad de
  acciones destructivas) — Nielsen Norman Group,
  nngroup.com/articles/top-10-application-design-mistakes
