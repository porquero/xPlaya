# B015 · Exportar registros a CSV

## Contexto: por qué B015 no era una sola tarea

`ESTADO.md` traía B015 como "Permisos globales | 6 sin implementar:
`user`, `export`, `massUpdate`, `groupEmailAccount`, `followerManagement`,
`message` | docs/09". Ese backlog no describe una función: describe seis
permisos DECLARADOS en `GlobalPermission` (ver docs/09) para los que
`isEnforced()` devuelve `false`, porque ninguno tiene todavía una
función real que gobernar - `docs/09` ya lo decía explícito: "esperan a
que exista la función que gobiernan".

Antes de tocar código se revisó si alguno de los seis ya estaba
resuelto por trabajo previo sin que `isEnforced()` lo reflejara -
puntualmente si las acciones masivas de B031/B033
(`EntityBulkDeletePageController`/`EntityBulkRunFormulaPageController`)
ya satisfacían `massUpdate`. No: las dos reusan el ACL fila por fila de
`DataAccess::update()`/`delete()`, nunca una escritura masiva
privilegiada - `massUpdate` sigue sin función propia.

Se presentó la situación a Cristian con cuatro opciones (Exportar,
Actualización masiva genérica, otro de los seis, o dejarlo en backlog).
Eligió **Exportar registros**.

## Qué se construyó

`Http\Controller\EntityExportController` (`GET /entities/{type}/export`):
descarga en CSV el mismo resultado que `EntityListPageController` ya
muestra en pantalla para `/entities/{type}` - misma búsqueda (`q`), mismo
ACL de fila y de campo (`DataAccess::list()`, la misma llamada), y las
mismas columnas configuradas en `layout/list`
(`EntityMeta::$layout->listFields`). No agrega ninguna noción nueva de
"qué mostrar": la pantalla de exportación es un formato de salida
distinto del mismo dato, nunca una fuente de verdad paralela.

Lo único nuevo que este permiso responde es una pregunta que ningún otro
permiso responde: si al actor se le permite sacar esos datos del sistema
como archivo. Un actor con Lectura completa sobre una entidad puede
seguir sin tener `export` - son preguntas distintas, igual que
`assignment` es una pregunta distinta de "¿puede editar `assignedUserId`?"
(ver la sección de `assignment` en docs/09).

### El permiso

`GlobalPermission::Export` ya existía, declarado y sin aplicar, desde
que se escribió el catálogo completo. Este cambio es de una sola línea
en `isEnforced()`: se agrega `self::Export` a los casos que devuelven
`true`. La pantalla `/admin/permissions/roles/{role}` ya listaba
"Exportar registros" como parámetro configurable desde siempre
(`PermissionRolePageController::GLOBAL_PERMISSION_LABELS`) - no hizo
falta tocar esa pantalla.

**A propósito, el seed no le da `export` a ningún rol** - ni siquiera a
Administrator. "Sin establecer" deniega, igual que cualquier otro
permiso global (ver la regla central de docs/09), y
`GlobalPermissionTest::test_not_set_grants_nothing_because_nothing_encloses_it()`
ya fija esto contra Administrator y `Export` específicamente, así que
sumar una fila de seed para `role-admin`/`export` habría roto ese test Y
`test_a_value_outside_the_parameter_domain_is_refused_not_guessed()`
(que inserta su propia fila `role-admin`/`export`/`team` y esperaría
chocar con la fila de seed en la clave única
`uq_role_permission_global`). Activarlo para un rol es una acción de
configuración de Cristian desde esa misma pantalla, no algo que este
cambio deba decidir por él.

### El controlador

`EntityExportController::__invoke()`:

1. Valida `{type}` contra `EntityMetaProviderInterface`, igual que el
   resto de los controladores de entidad genéricos.
2. Chequea `GlobalPermissionResolver::grants($actor, GlobalPermission::Export)`
   y, si falta, lanza `Symfony\Component\Security\Core\Exception\AccessDeniedException`
   (la de Symfony, no la de `Access\Exception`) - mismo patrón que
   `EntityCreatePageController::applyUserExtras()` ya usa para
   `ROLE_ADMIN`: el kernel la convierte sola en un 403, sin listener
   adicional.
3. Arma la misma `QueryCriteria` que el listado (mismo `q`, trim +
   vacío→null), pero SIN el límite de página de `EntityListPageController`
   (`MAX_LIMIT = 200`): recorre `DataAccess::list()` en lotes de 500
   filas (`BATCH_SIZE`), avanzando `offset` hasta cubrir `$result->total`,
   para no traer a memoria una tabla completa de una sola consulta.
4. Cada lote se escribe directo a un `StreamedResponse` con `fputcsv()`
   sobre `php://output` - el archivo se arma mientras se lee de la base,
   nunca se ensambla entero en memoria antes de responder.

Las cuatro resoluciones de valor que el listado ya usaba para que la
celda muestre una etiqueta en vez de un id/código crudo (B007
`enumLabels`, B034 `enumSourceLabels`, `relationLabels` de una relación
`BelongsTo`, B045 `dateDisplayValues`) están **duplicadas a propósito**
en este controlador, igual método casi al carácter - mismo criterio de
duplicación entre "vistas" que ya rige en todo `Http\Controller` (ver el
docblock de `SchemaEntityLayoutSmallListPageController`): esta pantalla
es su propio controlador, no una rama de `EntityListPageController`.
`enumSourceLabels`/`relationLabels`/`dateDisplayValues` se recalculan
POR LOTE (no una sola vez para todo el resultado) porque deduplican por
valor único DENTRO de las filas que reciben - recalcularlos por lote es
lo que mantiene acotado el costo cuando el resultado completo tiene
miles de filas, la misma razón por la que este controlador pagina en
primer lugar.

`fieldFormats()` (teléfono/email/url) del listado **no se duplicó**: en
pantalla solo decide si el valor se pinta como link `tel:`/`mailto:`/
`href` - el texto de la celda es idéntico con o sin formato, y un CSV no
tiene links.

### El CSV

- BOM UTF-8 al inicio del archivo: sin esto, Excel en Windows reabre el
  CSV interpretando tildes/ñ con la codificación del sistema en vez de
  UTF-8.
- Separador `;`, no `,`: Excel en configuración regional
  español/latinoamericana usa la coma como separador DECIMAL, así que
  un CSV separado por comas se abre entero en una sola columna - `;` es
  el separador de facto ahí.
- Encabezados resueltos con `Http\Labels::field($type, $columnName)` -
  el mismo texto que ya se ve en el `<th>` de la tabla
  (`entity/list.html.twig` usa `label(type ~ '.' ~ column)`, que pasa por
  el mismo servicio).
- Booleanos exportan como "Sí"/"No", igual que el badge del listado.
- Un valor nulo o vacío exporta como celda vacía - a diferencia del "—"
  que el listado pinta en pantalla, que es un placeholder puramente
  visual sin sentido en un archivo que otro sistema puede volver a
  importar.
- Nombre del archivo: `{type}-{fecha-hora}.csv` (`Content-Disposition:
  attachment`).

### La pantalla de listado

`EntityListPageController` agrega `canExport` al view-model
(`GlobalPermissionResolver::grants($actor, GlobalPermission::Export)`,
la misma pregunta que `EntityExportController` vuelve a hacer al
servir el archivo - duplicada a propósito para no mostrar un link que
el propio controlador de exportación rechazaría con 403 al hacer clic,
mismo criterio que `canCreate`/`canEditAny`/`canDeleteAny` ya usan). En
`entity/list.html.twig`, un botón "Exportar" en `page_actions` (junto a
"Nuevo"), gateado por `canExport`, que conserva la búsqueda activa
(`q`) - exportar siempre trae las mismas filas que el actor está viendo
en pantalla, nunca la tabla entera sin filtrar.

## Qué NO se tocó

- No hay migración nueva: `GlobalPermission::Export` y la tabla
  `role_permission_global` ya existían desde que se escribió el
  catálogo completo (ver docs/09). Habilitarlo es cambiar `isEnforced()`
  más código de consumo, no schema.
- No se tocó `seed_demo.sql` (ver más arriba, por qué).
- `EntityListPageController`/`entity/list.html.twig` no cambian su
  comportamiento para nadie sin `export`: el botón simplemente no
  aparece, igual que "Nuevo" ya se ocultaba sin `canCreate` (B003).
- `massUpdate`, `groupEmailAccount`, `followerManagement`, `user` y
  `message` siguen sin función propia - B015 avanzó un permiso de los
  seis, no los seis.

## Pendiente

- Actualizar `role_permission_global` con `export` para los roles que
  Cristian decida (por ejemplo Administrator) desde
  `/admin/permissions/roles/{role}` - sin eso, nadie ve el botón
  "Exportar" todavía, ni siquiera Administrator.
- Prueba de integración pendiente de escribir contra un `phpunit`/kernel
  de Symfony real (no disponible desde este entorno de edición): que el
  403 salte sin el permiso, que el CSV traiga las columnas/etiquetas
  correctas, y que el paginado por lotes cubra más de `BATCH_SIZE` filas
  sin perder ni duplicar ninguna.
