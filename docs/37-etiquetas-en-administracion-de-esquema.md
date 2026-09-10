# 37 — Etiquetas administrables en la administración de esquema

## Pedido

Backlog B009, dejado pendiente explícitamente en docs/27: "conectar `label()`
en las pantallas de administración de esquema (hoy muestran nombres
técnicos)". Cristian pidió continuar con B009.

## Por qué había quedado afuera

docs/27 construyó todo el motor de etiquetas (`Label`, `LabelResolver`,
`Http\Labels`, `Http\Twig\LabelExtension`) y lo conectó en las pantallas de
negocio (`entity/{list,detail,edit,new}.html.twig`), pero dejó
`admin/schema/*.html.twig` sin tocar a propósito: son pantallas de
`ROLE_ADMIN`, no las que ve un usuario de negocio día a día, así que no
bloqueaban el objetivo original del pedido.

## Qué se hizo

Las nueve plantillas de `Resources/views/admin/schema/` que muestran un
nombre de entidad, campo o relación ya existente pasan ahora ese nombre por
`label()`: `list.html.twig`, `entity_detail.html.twig`, `field_edit.html.twig`,
`field_new.html.twig`, `field_type_change.html.twig`, `relation_new.html.twig`,
`type_change_job.html.twig`, `entity_formula.html.twig`. (`entity_new.html.twig`
no cambió: ahí se está *creando* una entidad, no mostrando una que ya tiene
etiqueta.)

Criterio, distinto al de las pantallas de negocio: en `entity/list.html.twig`
la etiqueta REEMPLAZA al nombre técnico en la columna, porque ahí no importa.
Acá sí importa — un administrador de esquema necesita el nombre lógico exacto
para ubicar la entidad en el código, escribir una fórmula, o simplemente saber
qué está borrando — así que el patrón es **etiqueta como texto principal,
nombre técnico al lado en `<code>`**, nunca uno reemplazando al otro. Mismo
criterio en los tres lugares que ya mostraban un nombre técnico "puro": la
lista de entidades, la tabla de campos y la de relaciones de
`entity_detail.html.twig`.

El título de página, la miga de pan y los textos de alerta ("La entidad X
está definida en código...") pasan a mostrar la etiqueta sola, sin el nombre
técnico al lado — mismo criterio que ya usaba `entity/detail.html.twig` para
su título y su link "Volver a Cuentas". Los recuadros explícitamente
técnicos como "Nombre lógico: `creditLimit`" (regla 11, campo inmutable) no
se tocaron como tales, pero sumaron una línea "Etiqueta:" arriba para no
perder la referencia legible.

**"Nueva relación" (`relation_new.html.twig`)**: el `<select>` de "Entidad
relacionada" ahora lista las etiquetas en vez de los nombres técnicos (el
`value` enviado al servidor sigue siendo el nombre técnico, sin cambios). El
diagrama en vivo y el resumen en lenguaje llano
(`backend/assets/app.js`) leían `form.dataset.entity` y `otherEntity.value`
directo — ambos nombres técnicos — para armar las etiquetas
"apunta a X"/"agrupa los Y". Se sumó un atributo nuevo,
`data-entity-label`, con la etiqueta de "esta entidad", y el script ahora lee
el texto de la opción elegida del `<select>` (ya en etiqueta) en vez de su
`value` para la entidad relacionada. Nada de esto toca qué se envía al
servidor ni cómo se arma la relación — solo lo que se muestra mientras se
completa el formulario.

## De paso: dos archivos que el barrido de docs/36 no había cubierto

Al tocar `backend/assets/app.js` para lo de arriba, apareció ahí mismo una
docena de citas a `docs/NN` en comentarios que el barrido de docs/36 no
había limpiado — ese archivo vive en `backend/assets/`, fuera del alcance
que se cubrió en esa ronda (`packages/xplaya-core/src/`, `backend/{config,
tests,src/Custom}`, `database/`). Se limpiaron con el mismo criterio de
docs/36 (borrado si eran decorativas, reformulación si estaban tejidas en
la explicación). Una revisión rápida de los archivos sueltos en la raíz del
proyecto y en `backend/` encontró dos casos más: un comentario en
`deptrac.yaml` y el campo `"description"` de `backend/composer.json` — los
dos también citaban `docs/NN` fuera de un `.md`, y también se limpiaron.
Regla 14 no distingue por tipo de archivo ni por carpeta.

## Qué falta

Nada pendiente de B009 en sí. Sigue abierto, y no es parte de esta ronda:
no hay forma de traducir el valor de una opción dentro de un campo (por
ejemplo un `Enum`), que ya estaba anotado como pendiente en docs/27 y
depende de que `Enum` tenga primero un catálogo real de valores
(`SchemaSynchronizer::UNSUPPORTED_FIELD_TYPES`).
