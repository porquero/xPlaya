# 119 — La actividad como origen de informes

Al crear un informe, la lista de entidades incluye ahora **Actividad** (`RecordActivity`).
Con ella un informe puede contar y agrupar los movimientos de todos los registros — por
persona, por entidad, por tipo de movimiento o por día — y llevarlos a un panel de un tablero
como cualquier otro informe.

## Cómo está hecho

El historial (docs/94) ya vive en una sola tabla, `xplaya_record_activity`. En vez de un
origen de datos aparte, esa tabla se declara como una entidad más
(`Schema/Definition/RecordActivityDefinition.php`): `DataAccess::aggregate()`/`list()`, los
filtros, el período, el desglose y los gráficos funcionan sin código nuevo. Campos: fecha,
persona (relación con User), movimiento (creó, actualizó, eliminó, comentó, comentario de una
regla), entidad, registro y detalle. En un informe, la entidad se muestra con su etiqueta
(`ReportResultPresenter`).

## Solo lectura

Nadie la escribe por las pantallas ni por la API: el motor la llena solo. Lo garantiza
`Access/ReadOnlyEntities.php`, consultado por `ScopeResolver::resolve()`: toda acción distinta
de leer se deniega, también para un administrador de plataforma y para las reglas automáticas.

## Quién la ve

El permiso de lectura se siembra solo para el rol Administrator. Quien pueda leer esta
entidad ve el historial completo en sus informes, sin el filtro por acceso al registro que sí
aplica `/admin/activity` (docs/117): dale ese permiso solo a quien deba ver toda la actividad.

## Instalar en una base existente

`database/migraciones/119-actividad-como-origen-de-informes.sql` (repetible): fila en
`xplaya_entity_type`, permiso de lectura del rol Administrator y etiquetas en español e inglés.
