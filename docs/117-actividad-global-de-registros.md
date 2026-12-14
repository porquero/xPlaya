# 117 — Vista global de actividad de los registros

El historial de cada registro (docs/94) vive en una sola tabla, `xplaya_record_activity`,
para todas las entidades. Hasta ahora solo se leía de a un registro, en la columna derecha
del detalle. `/admin/activity` (menú Administración > Actividad) lo muestra completo.

## Qué ofrece

Lista de lo más nuevo a lo más antiguo, 50 por página, con filtros por **entidad** (solo las
que guardan historial), **persona** (quienes aparecen como autores, incluido «Sistema» para
las reglas automáticas) y **movimiento** (creó, actualizó, eliminó, comentario, comentario de
una regla). Cada fila trae cuándo, quién (y la regla, si fue una), el registro con enlace,
y el detalle: los campos que cambió o el texto del comentario.

## Quién ve qué

La pantalla es solo para administradores (`ROLE_ADMIN`). Aun así, cada entrada se comprueba
contra el acceso de quien mira: el registro se lee con `DataAccess::find()` con su propio
contexto, de un cambio solo se ven los campos que puede leer, y el nombre y el enlace salen de
lo que puede ver. Una entrada de un registro que ya no existe o que no puede leer solo la ve un
administrador de plataforma. Como la comprobación es por página, una página puede traer menos
de 50 filas si se ocultaron entradas.

## Dónde está

`ActivityGatewayInterface::search()`/`actorIds()` (`PdoActivityGateway`), `ActivityLog::search()`,
`Http/Controller/ActivityAdminPageController.php` y `Resources/views/admin/activity/list.html.twig`.
Sin cambio de esquema; la migración `117-actividad-global-de-registros.sql` agrega el item de
menú y las etiquetas en inglés.
