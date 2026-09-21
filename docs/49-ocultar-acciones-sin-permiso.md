# 49 — B003: ocultar "Nuevo"/"Editar"/"Eliminar" sin permiso

## Pedido

Backlog B003 (docs/14 §6): "Ocultar en el CRUD las acciones que el rol no
tiene permitidas (hoy se entera recién al enviar)". `entity/list.html.twig`
y `entity/detail.html.twig` mostraban los links "Nuevo"/"Editar"/
"Eliminar" siempre, sin condición — un actor sin el permiso correspondiente
recién se enteraba al enviar el formulario (un error en la edición) o con
un flash al borrar. `find()`/`list()` ya filtraban qué registros llegaban a
mostrarse; esto no era una brecha de seguridad, era una mejora de UX
pendiente, tal cual quedó documentado en su momento.

## Qué se hizo

**Dos métodos nuevos en `DataAccessInterface`/`DataAccess`:**

- `canEditAny(string $entityType, UserContext $actor): bool` — a nivel de
  ENTIDAD, no de fila: `true` si alguno de los roles del actor tiene algún
  nivel de Edit (own/team/all) sobre `$entityType`, sin importar si
  alcanza esta fila puntual. Implementación: un `scopeResolver->resolve()`
  y listo, mismo costo que `creatableFieldNames()`.
- `isDeletable(string $entityType, string $id, UserContext $actor): bool`
  — a nivel de FILA: mismo par resolve+fetchRow+rolesWithAccessToRow que
  ya usan `editableFieldNames()`/`delete()`, pero de solo lectura y
  devolviendo un booleano en vez de tirar excepción o traer nombres de
  campo (borrar no tiene granularidad de campo que exponer).

**`EntityListPageController`** pasa `canCreate` (via `creatableFieldNames()
!== []`, ya existía) y `canEditAny` a `list.html.twig`. **`entity/
list.html.twig`** envuelve el botón "Nuevo" en `{% if canCreate %}` y el
link "Editar" de cada fila en `{% if canEditAny %}`.

**`EntityDetailPageController`** calcula `editableFieldNames()` UNA sola
vez en `__invoke()` (antes se recalculaba también dentro de `auditInfo()`
para `canEditAssignment` — ahora se pasa como parámetro) y agrega
`isDeletable()`; pasa `canEdit`/`canDelete` a `entity/detail.html.twig`,
que envuelve "Editar" en `{% if canEdit %}` y el `<form>` de "Eliminar" en
`{% if canDelete %}`.

## Decisión de alcance: precisión por fila solo en el detalle

`canEditAny()` es deliberadamente a nivel de ENTIDAD para la lista, no por
fila — no existe un `editableFieldNames()` por lote. Cerrar la fila
puntual (un actor con alcance 'own'/'team' que no llega a ESTA fila en
particular) exigiría un `editableFieldNames()` (fetchRow +
rolesWithAccessToRow, con su propio `findRolePermissions()`) por cada fila
de la página — exactamente el tipo de N+1 que `DataAccess::maskRows()` ya
evita explícitamente para Lectura con `warmRecordTeamIds()` (ver su propio
comentario: "el mask se computa por fila por diseño, pero eso no puede
significar un N+1"). No hay hoy un mecanismo equivalente para Edit, y
construir uno para este ítem puntual quedó fuera de alcance.

En la práctica esto cierra el caso más común y más molesto — un rol sin
NINGÚN permiso de edición sobre la entidad (de solo lectura, o un rol como
Finance Analyst con `read-all` pero sin `edit`) ya no ve el link "Editar"
en absoluto. El caso más fino — un Sales Rep con alcance 'team' que ve una
fila que pertenece a otro equipo — sigue avisando recién al enviar, en la
lista; en el DETALLE de esa misma fila sí queda preciso, porque ahí ya
hay una sola fila cargada y el costo extra es un `fetchRow()` más, no
multiplicado por N.

`isDeletable()` sí es preciso por fila desde el arranque porque solo se
usa en el detalle (un registro a la vez) — "Eliminar" nunca apareció en la
lista.

## Tests

`DataAccessTest.php` (integración, contra base real): `canEditAny()`
verdadero para un rol con algún alcance de Edit (Sales Rep sobre Account),
falso para uno sin ningún permiso de Edit (Finance Analyst, que tiene
read-all pero no edit — mismo par ya usado en
`test_read_all_does_not_imply_edit`); `isDeletable()` verdadero para quien
puede borrar (Account Manager), falso para quien no (Sales Rep, mismo par
ya usado en `test_delete_is_logical_and_needs_its_own_permission`) y falso
para un id inexistente.

## Qué falta

`phpunit`/`deptrac` reales (no corren en este entorno, sin `vendor/`
instalado) y que confirmes en el navegador: con un rol sin permiso de
Editar en absoluto sobre una entidad, que el link desaparezca de la lista
y del detalle; con un rol sin permiso de Borrar, que el botón desaparezca
del detalle; que un rol con permiso normal siga viendo los tres como
siempre.
