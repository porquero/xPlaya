# 52 · Borrado masivo en el CRUD genérico (B031)

## Pedido de Cristian (verbatim)

> En la vista lista de registros agrega la opción para ejecutar acciones
> masivas a múltiples registros:
>
> * A cada registro agrega un check para poder seleccionarlo
> * Al seleccionar uno o más debe aparecer un botón de lista desplegable
>   para seleccionar la acción masiva
> * Inicia la implementación para borrar masivamente
> * Considera que la selección de registros debe funcionar luego de
>   realizar una búsqueda también

## Alcance de esta primera versión

"Inicia la implementación" se tomó literal: la infraestructura (casillas,
"seleccionar todo", dropdown de acción) queda armada para sumar más
acciones masivas después sin rehacerla, pero la única acción real hoy es
**Eliminar**. Ninguna acción masiva viaja por fuera del CRUD genérico
existente: cada registro seleccionado pasa, uno por uno, por el mismo
`DataAccess::delete()` que ya usa el borrado individual - la misma
resolución de permiso own/team fila por fila, el mismo soft delete
(regla 9, `deleted = 1`, nunca un `DELETE`/`UPDATE` masivo directo contra
la tabla).

"La selección debe funcionar luego de una búsqueda" se resolvió
literalmente: la selección es la lista de casillas tildadas en el HTML
que el navegador ya tiene en pantalla - esa lista, sea la que sea, ya
refleja cualquier filtro `q=`/paginación aplicado, porque las filas que
no matchean el filtro ni siquiera se renderizaron. No hace falta ningún
mecanismo especial para que la selección "funcione" tras buscar: alcanza
con que el formulario que las envía preserve el mismo `limit`/`offset`/
`q` de la búsqueda activa al volver, para que el usuario no aterrice de
vuelta en la lista sin filtrar después de borrar.

## Qué se hizo

### 1. `DataAccessInterface::canDeleteAny()` (nuevo)

Mismo gate que `canEditAny()` (B003) ya usa para "Editar", ahora para
"Eliminar":

```php
public function canDeleteAny(string $entityType, UserContext $actor): bool
{
    return !$this->scopeResolver->resolve($actor, $entityType, Action::Delete)->noAccess;
}
```

A nivel de ENTIDAD, sin fila por fila - evita un `isDeletable()` por cada
fila de la lista (el mismo N+1 que `canEditAny()` ya evita para Editar).
Un rol sin NINGÚN acceso de borrado sobre la entidad no ve ni la columna
de casillas. El caso de una fila puntual fuera del alcance own/team de
este actor sigue resolviéndose donde siempre - `DataAccess::delete()`,
fila por fila, en el momento de borrar - esto solo evita ofrecer una UI
que terminaría rechazando todo al enviar.

### 2. Casillas + barra de acción masiva en `list.html.twig`

Toda la tabla queda envuelta en un único `<form method="post" action=
".../bulk-delete">` (los `<a>` de "Editar" y paginación adentro no se ven
afectados - solo un submit real dispara el POST). Tres hidden dentro de
ese form (`limit`, `offset`, `q`) son lo que le permite al controlador
volver a la MISMA página/búsqueda de la que partió, en vez de resetear a
la lista sin filtrar.

Una casilla por fila (`name="ids[]"`) y una "seleccionar todo" en el
`<thead>`, ambas solo si `canDeleteAny`. Una barra (`.card-header`) nace
oculta (`d-none`) y un script vainilla la muestra apenas hay 1+ casilla
tildada, con un dropdown Bootstrap ("Acción masiva") que hoy ofrece un
solo ítem, "Eliminar seleccionados" (`confirm()` antes de enviar, mismo
patrón que ya usa el borrado individual en `detail.html.twig`). Sin JS,
la barra nunca se muestra - degradación tranquila: no hay forma de que
lleguen ids al controlador sin que el usuario haya tildado algo a
propósito.

"Seleccionar todo" selecciona todo lo que hay en la PÁGINA actual (ya
filtrada por `q` si venís de buscar), nunca todo lo que matchea la
búsqueda en TODAS las páginas - ver la sección "Qué queda afuera".

### 3. `EntityBulkDeletePageController` (nuevo)

`POST /entities/{type}/bulk-delete` - versión masiva de
`EntityDeletePageController`, misma lógica de a un registro repetida N
veces:

```php
foreach ($ids as $id) {
    try {
        $this->dataAccess->delete($type, $id, $actor);
        ++$deleted;
    } catch (AccessException) {
        ++$failed;
    }
}
```

Un id fuera de alcance de este actor (permiso own/team que no llega a
ESA fila puntual), ya borrado, o que nunca existió, cuenta como fallo -
`delete()` tira `AccessDeniedException` en los tres casos - y NUNCA
interrumpe el resto del lote: sigue intentando con los ids que quedan.
Al volver, un flash informa "N eliminados"/"M no se pudieron eliminar"
por separado, sin que un solo id problemático bloquee el resto.

`ids[]` vacío (por ejemplo, un POST manual sin ninguna casilla) no toca
la base y vuelve con un flash de aviso, en vez de silenciosamente no
hacer nada.

## Qué queda afuera de esta primera versión (a propósito)

- **"Seleccionar todo lo que matchea la búsqueda" en TODAS las páginas**:
  hoy la selección es literal - las filas tildadas en la página que el
  navegador tiene en pantalla. Un catálogo de 500 filas con
  `limit=25` requeriría tildar página por página, o subir `limit` a mano
  en la URL. Extenderlo a "seleccionar los N que matchean, en todas las
  páginas" es una funcionalidad real aparte (necesita mandar el criterio
  de búsqueda al servidor en vez de una lista de ids, y una UI que deje
  claro qué se está seleccionando) - fuera de "inicia la implementación".
- **Otras acciones masivas**: el dropdown queda con espacio para sumar
  más (reasignar, exportar, etc.) sin tocar el mecanismo de
  selección/toggle - ninguna se implementó todavía, Cristian pidió
  explícitamente empezar por Eliminar.
- **Reporte fila por fila de qué id falló y por qué**: el flash agrega
  solo un conteo ("N eliminados, M no se pudieron"), no la lista de
  cuáles - suficiente para la primera versión, ampliable si hace falta
  más detalle.

## Tests nuevos

`backend/tests/Integration/DataAccessTest.php`:
- `test_can_delete_any_is_true_when_the_role_has_some_delete_access` /
  `test_can_delete_any_is_false_with_no_delete_access_at_all`.
- `test_deleting_multiple_ids_continues_past_a_denied_one_instead_of_stopping`:
  reproduce el mismo bucle que `EntityBulkDeletePageController` hace -
  dos registros, uno alcanzable por el actor y otro no, confirma que el
  alcanzable se borra y el otro queda intacto sin que la excepción del
  segundo aborte el primero. No hay tests de controlador en este
  proyecto (ver el docblock de la clase) - esto prueba, al nivel que sí
  se prueba, el comportamiento real que el controlador ejecuta.

## Qué falta para probarlo

- `phpunit`/`deptrac` reales (no corren en este entorno).
- Confirmar en el navegador: tildar 2+ registros hace aparecer la barra
  con el dropdown; "Eliminar seleccionados" pide confirmación y borra
  solo lo tildado; la página vuelve al mismo `q`/`offset` de antes.
- Confirmar que un rol sin permiso de borrado sobre la entidad (por
  ejemplo Finance Analyst en Account) no ve ninguna casilla ni la barra.
- Confirmar el caso mixto: un rol con borrado team-scoped que tilda una
  fila propia y una ajena en la misma tanda - la propia se borra, la
  ajena no, y el flash informa los dos conteos por separado.
