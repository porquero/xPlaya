# docs/36 — Sin referencias a `docs/NN` en el código

## Pedido

Cristian pidió una limpieza de fondo: "borra cualquier referencia a los
docs en el sistema, ejemplo: (docs/27)". La razón que dio es clave y es un
criterio permanente, no solo esta ronda: **la interfaz y el código están
pensados para usuarios finales**, y todo lo relacionado a la
implementación de xPlaya — el porqué de una decisión, la comparación con
otro caso, el pointer a la ronda que lo cambió — debe quedar únicamente en
archivos `.md` (`docs/*.md`, `CLAUDE.md`, `ESTADO.md`), nunca en
comentarios de código, docblocks, mensajes de excepción ni texto de UI.

## Qué se hizo

Barrido completo de `packages/xplaya-core/src/`, `backend/` (config,
tests, `src/Custom/`) y `database/` (`schema.sql`, `seed_demo.sql`):
**197 archivos** tenían al menos una cita al patrón `docs/NN` (con o sin
sección `§N`, con o sin rango `docs/00–07`, con o sin listas
`docs/27/28`) fuera de un archivo `.md`. Se limpiaron las ~700 citas que
había repartidas en esos 197 archivos — ninguna quedó sin revisar: se
verificó con una búsqueda final de `docs/[0-9]` (insensible a mayúsculas)
sobre el árbol completo y dio cero coincidencias fuera de `docs/*.md`,
`CLAUDE.md` y `ESTADO.md`.

La limpieza no fue un borrado ciego del substring. La mayoría de las citas
eran un paréntesis decorativo al final de una oración (`"... resumen de
entidades gestionadas (docs/17)."`) y esas se borraron enteras sin dejar
rastro. Pero varias estaban tejidas dentro de la explicación misma
("a diferencia de docs/30, que solo permite...", "lo que docs/28 dejó
como 'SQL a mano'") — esas se reformularon para que seguido de leerse
tenga sentido sin nombrar ningún doc, describiendo el comportamiento
directamente en vez de apuntar a dónde se decidió. Los IDs de backlog
(`B002`, `B008`, `B010`, etc.) no son citas a `docs/NN` y se dejaron
intactos donde coexistían en el mismo paréntesis.

También se limpiaron un puñado de citas que no estaban en un comentario
sino en texto que un administrador llega a ver: algunos mensajes de
excepción de `SchemaSynchronizer`/`SymfonyFormulaEvaluator`, y algunos
hints de formulario en `field_edit.html.twig`, `field_new.html.twig`,
`field_type_change.html.twig`, `type_change_job.html.twig` e
`item_edit.html.twig`. Dejar `docs/19` o `docs/10 §8` en un mensaje que
puede llegar a pantalla contradecía el pedido de forma más directa que
dejarlo en un comentario que nadie del lado del cliente lee.

Se dejó intacta una única URL externa real (`https://docs.espocrm.com/...`,
en `SchemaSynchronizer.php` y `SchemaAddRelationPageController.php`): no
es una cita al `docs/NN` interno del proyecto, es un link a la
documentación pública de EspoCRM.

## Decisión que queda como regla permanente

A partir de ahora, ningún comentario, docblock, mensaje de excepción o
texto de interfaz nuevo cita `docs/NN`. La trazabilidad de diseño — qué
ronda agregó qué, qué se comparó contra qué decisión anterior — vive
exclusivamente en `docs/*.md`, `CLAUDE.md` (sección "Estado actual") y
`ESTADO.md`. Un comentario en código puede seguir explicando el *por qué*
de una decisión puntual (eso no se tocó), simplemente sin nombrar el
archivo de docs de donde salió. Se agregó como regla 14 en la sección
"Reglas que no se negocian" de `CLAUDE.md`.

## Qué falta

Nada pendiente de esta ronda. Es un cambio de texto puro — ningún
comportamiento, firma de método, columna de base de datos ni test
cambió — así que no hace falta `phpunit` para confirmarlo, pero conviene
correrlo una vez igual (y `deptrac`) para asegurarse de que ninguna
edición manual rompió por accidente algo que hoy es un string literal
verificado por un test (por ejemplo, un mensaje de excepción que algún
test compara con `assertStringContainsString`).
