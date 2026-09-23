# 63 · B037: crear un registro relacionado (hijo) desde un modal en el detalle del padre

Pedido de Cristian, verbatim (backlog B037, "reportado en vivo"):

> Botón en `div.card-actions` del detalle de un registro (el padre) para
> crear un registro relacionado (hijo) desde un modal con el formulario de
> alta, asociándolo automáticamente al guardar.

## El problema

Cada card de "registros relacionados" en el detalle de un registro (una
relación `HasMany` por FK, ver docs/47 §B004) ya tenía un botón
"Seleccionar registros relacionados" para ASOCIAR un hijo que ya existe -
pero si el hijo todavía no existía, el único camino era: abrir el listado
de esa entidad en otra pestaña, "Nuevo registro", completar el formulario
entero (incluyendo buscar y elegir el padre a mano en el picker `relation`
del campo FK), guardar, volver al detalle del padre y recién ahí asociarlo.
Un rodeo largo para el caso más común - crear un hijo que nace ya
perteneciendo a este padre concreto.

## Diseño

Un botón nuevo "Nuevo {hijo}" en el `card-actions` de cada card, a la
izquierda del "Seleccionar registros relacionados" existente, que abre un
modal (`create-child-modal-{{ section.name }}`) con un `<iframe>` cargando
de punta a punta la pantalla real de alta del hijo
(`/entities/{hijo}/new`), con tres datos extra en la query string:
`parentType`, `parentId`, `parentRelation`. Deliberadamente NO es un
formulario "mini" ni una copia recortada del alta - es la MISMA pantalla
que "Nuevo registro" desde el listado, con el mismo layout, las mismas
validaciones, los mismos campos calculados/requeridos - la única
diferencia es que el campo FK hacia el padre llega ya resuelto y
bloqueado.

**Alcance: solo el caso FK (`HasMany` sin `viaTable`)**. Una relación
`ManyToMany` (B004, con tabla de junction) queda deliberadamente fuera de
esta versión - ver "Deliberadamente fuera de esta versión" más abajo.

### Encontrar qué campo del hijo apunta al padre

`EntityCreatePageController` gana `parentContext(Request, EntityMeta,
UserContext): ?array`, que hace lo mismo que ya hacía
`EntityRelationAttachController::__invoke()` (docs/47) para distinguir el
caso FK del caso junction, pero mirándolo desde el lado del HIJO en vez
del padre: lee `parentType`/`parentId`/`parentRelation` de la query
string, busca esa relación en el `EntityMeta` del padre
(`EntityMeta::relation()`), y confirma que es
`RelationType::HasMany` con `viaTable === null` apuntando a este tipo de
entidad. Si cualquiera de esos pasos no encaja (relación inexistente,
`ManyToMany`, tipo de destino distinto), `parentContext()` devuelve
`null` y la pantalla se comporta exactamente como un alta normal, sin
padre - nunca un error 500 por una URL manipulada a mano.

Para saber CUÁL campo del hijo hay que setear, se duplicó (mismo criterio
de duplicación deliberada que `relationLabels()` entre
`EntityCreatePageController`/`EntityEditPageController`/
`EntityDetailPageController`, ver docs/62) el patrón de
`EntityRelationAttachController::reciprocalFkField()` - recorrer las
relaciones del hijo buscando una `BelongsTo` hacia el tipo del padre y
devolver `{relacion}Id`. La única diferencia con el original: la copia de
`EntityCreatePageController` devuelve `null` en vez de lanzar
`\LogicException` cuando no encuentra nada, porque acá degradar a "alta
sin padre" es la respuesta correcta, no un error de programación.

`parentContext()` también valida, con un `find()` normal (osea con el
mismo `UserContext` del actor, sin ningún atajo de permisos), que el
padre exista y el actor pueda LEERLO - si no, también degrada a `null`.
Ni crear el hijo ni asociarlo al padre requieren que el actor pueda
EDITAR el padre en ningún momento - mismo modelo de permisos que ya
usaba `EntityRelationAttachController::__invoke()` para "asociar un
existente" (docs/47): la única ACL que importa es Create sobre el hijo,
aplicada por `DataAccess::create()` como siempre.

### El campo bloqueado

`EntityFormField` gana `public readonly bool $locked = false` (ver su
propio docblock) y `EntityFormFields::build()` un parámetro nuevo
`array $lockedFields = []`, que marca `locked: true` solo en la rama del
widget `relation` cuando el nombre lógico del campo está en esa lista -
en la práctica, siempre y solo el campo FK que `parentContext()`
resolvió. Es un concepto DISTINTO de `$editable === false` (docs/33): un
campo no-editable no tiene ningún elemento con `name`, nunca viaja en el
POST; un campo `locked` sí lleva un `<input type="hidden">` con el valor
- el actor genuinamente PUEDE escribir ese campo (`$editable` sigue en
`true`), sólo que en este alta puntual no tiene sentido volver a buscar
un padre que ya se sabe de antemano. `_form_fields.html.twig` gana una
rama nueva (`field.widget == 'relation' and field.locked`, antes de la
rama normal del picker `relation`) con el mismo texto de solo lectura
que ya usa la rama `not field.editable` (label resuelto vía
`field.relationLabel`), más un ícono de candado y el input oculto.

### El override de seguridad en el POST

`EntityCreatePageController::__invoke()`, cuando `parentContext() !==
null`, fuerza `$data[$fkField] = $parentContext['id']`
INCONDICIONALMENTE, pisando lo que sea que haya llegado en el input
oculto - a propósito, para que manipular ese valor desde las devtools del
navegador nunca sirva para asociar el hijo nuevo a un padre distinto (y
potencialmente inaccesible para este actor) del que esta misma request ya
validó que el actor puede leer. El actor no elige el padre en este
formulario - lo elige al abrir el modal correcto, y el servidor es quien
decide qué padre es ese, no el cliente.

### El modal y el iframe: por qué, y cómo se cierra solo

El formulario de alta necesita su chrome completo de Tabler/`app.js`
(un campo `relation` normal dentro del formulario del hijo sigue abriendo
SU PROPIO picker/modal, que a su vez necesita Bootstrap ya cargado) pero
NO necesita ni sidebar ni topbar - va a vivir dentro de un `<iframe>` de
~480px dentro de un modal. Se agregó `_blank_layout.html.twig`, que
extiende `base.html.twig` DIRECTAMENTE (el chrome verdaderamente
universal: doctype, script de tema oscuro/claro, `importmap('app')`) en
vez de `_app_layout.html.twig` (que agrega sidebar/topbar encima).
`entity/new.html.twig` elige entre los dos layouts con un `extends`
condicional (Twig admite un ternario ahí directo) según si
`parentContext` viene seteado.

El iframe usa `data-src` en vez de `src` en el markup - `app.js` recién
lo carga en el evento `shown.bs.modal` del modal que lo contiene (mismo
criterio que ya usan los otros pickers de este mismo componente: "cada
apertura arranca de cero", nunca un formulario a medio completar de la
vez anterior) y lo vuelve a `about:blank` en `hidden.bs.modal`.

Un alta EXITOSA no redirige el iframe - redirige `window.top` a la
página completa del detalle del padre (nueva vista
`entity/_embedded_create_success.html.twig`, una página HTML standalone
con un único `<script>window.top.location.href = {{ redirectUrl
|json_encode|raw }};</script>`). El resultado práctico es que el modal
"se cierra solo": la ventana entera se recarga con el padre actualizado
(la card del hijo recién creado ya aparece en la lista), sin necesitar
ningún `postMessage` ni polling entre el iframe y la página que lo
contiene. "Cancelar", dentro del iframe, hace lo mismo
(`window.top.location.reload()`) en vez de ir al listado del hijo como
hace el "Cancelar" del alta normal - volver a la MISMA pantalla de
detalle del padre es lo único que tiene sentido acá.

Un error de validación (un campo requerido vacío, por ejemplo) SÍ se
re-renderiza dentro del propio iframe, igual que un alta normal - Cristian
ve el mensaje de error y corrige sin perder el modal ni el padre ya
asociado en el campo bloqueado.

### El botón: solo cuando de verdad se puede crear

`EntityDetailPageController::relatedSections()` calcula
`canCreateChild` por sección: `true` solo cuando la relación es el caso
FK (mismo chequeo que ya hacía para decidir "Seleccionar registros
relacionados" vs. nada) Y el actor tiene al menos un campo con permiso de
Create sobre el hijo (`DataAccess::creatableFieldNames() !== []` - mismo
chequeo, mismo criterio, que ya usa el listado para mostrar/ocultar
"Nuevo registro", B003/docs/49). El botón "Nuevo {hijo}" no aparece en
absoluto cuando no aplica - nunca un botón deshabilitado ni un modal que
al abrirse muestra un error de permisos.

## Deliberadamente fuera de esta versión

- **`ManyToMany` queda fuera** - "Nuevo {hijo}" solo aparece para
  relaciones FK (`HasMany` sin `viaTable`). Asociar un hijo NUEVO a una
  relación `ManyToMany` (B004) necesitaría crear el hijo Y despues
  escribir la fila de junction (`DataAccess::attachManyToMany()`) - un
  paso extra que esta ronda no cubre; hoy esas relaciones solo pueden
  asociar un registro YA EXISTENTE vía "Seleccionar registros
  relacionados".
- Ningún cambio de esquema ni de datos - toda la funcionalidad es
  PHP/Twig/JS.
- El botón "Nuevo {hijo}" no reemplaza a "Seleccionar registros
  relacionados" - conviven, uno para crear, el otro para asociar un
  existente.
- Sin ningún mecanismo de `postMessage` entre iframe y página contenedora
  - la redirección de `window.top` alcanza para todo este flujo.

## Falta para probarlo

- En el navegador: abrir el detalle de un registro con al menos una
  relación `HasMany` por FK (por ejemplo, un `Cliente` con
  `SimulacionCredito` relacionadas) y confirmar que aparece el botón
  "Nuevo {hijo}" junto a "Seleccionar registros relacionados".
- Abrir el modal, confirmar que carga el formulario de alta completo del
  hijo, con el campo hacia el padre ya mostrado como texto de solo
  lectura (con el ícono de candado) en vez del picker de búsqueda
  habitual.
- Completar el formulario y guardar: confirmar que el modal se cierra
  solo y la página del padre se recarga mostrando el hijo recién creado
  en la card de relacionados.
- Provocar un error de validación a propósito (dejar vacío un campo
  requerido del hijo) y confirmar que el error se muestra DENTRO del
  modal, sin perderlo ni recargar la página de atrás.
- Confirmar que con un rol sin permiso de Create sobre el hijo, el botón
  "Nuevo {hijo}" no aparece en absoluto.
- Confirmar que una relación `ManyToMany` (por ejemplo, si existe alguna
  ya declarada) NUNCA muestra este botón - solo "Seleccionar registros
  relacionados".
