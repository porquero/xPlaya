# 123 — Fases pendientes para proyectos de despacho, alertas y cupos

Estado del plan de ampliación de xPlaya para este tipo de proyectos (el análisis original partió de un TDR de alertas en situaciones de calle; todo lo siguiente es genérico).

| Fase | Contenido | Estado |
|---|---|---|
| 0 | Setup IA conoce el campo archivo y el prompt coincide con el código | Hecha |
| 1 | Conectores salientes, cola con reintentos, lecturas programadas, entrada por API (docs/120) | Hecha (falta correr el guion de verificación contra MariaDB) |
| 2 | Importación de CSV con actualización por campo identificador (docs/122) | Hecha, con límites listados allí |
| 3 | Funciones de fecha y promedio de minutos en informes (docs/121) | Hecha |
| 4 | Avisos y notificaciones | Pendiente |
| 5 | Uso en terreno | Pendiente |
| 6 | Asignación más inteligente | Pendiente |
| 7 | Seguridad y cierre de contrato | Pendiente |
| 8 | Pruebas y proceso | Pendiente |

## Antes de seguir: deudas de las fases hechas

- Correr `docs/120-guion-de-verificacion.md` completo en un entorno con MariaDB y cron; ninguna prueba de integración de la Fase 1, 2 ni 3 se ha podido ejecutar.
- Agregar al guion una parte para la importación (docs/122 §6) y la medida de minutos (docs/121 §5).
- Fase 2b: ensayo sin guardar, deshacer por lote, asociación manual de columnas, relaciones por nombre, archivos grandes en segundo plano.
- Fase 3b: informes con formato de duración («1 h 25 min») en vez de minutos; funciones `startOfDay`/`endOfDay` si un plazo debe vencer a fin de día; plazos en horario hábil (excluir noches y feriados) — hoy un plazo corre las 24 horas.

## Fase 4 — Avisos y notificaciones

**Hecha (docs/124): bandeja interna, correo y acción `notify`.** Quedan pendientes las notificaciones push (junto con la PWA de la Fase 5) y una retención configurable por pantalla. El diseño original sigue abajo.

**Objetivo:** que una regla pueda avisar a una persona sin que esa persona tenga que mirar el sistema (avisos automáticos, escalamiento cuando un plazo vence).

- Acción de regla `notify` con tres canales: **bandeja interna** (campana con contador en la barra superior, lista de avisos por usuario, marcar leído), **correo** (SMTP configurable en `/admin/settings`, con plantilla de asunto y cuerpo con `{campo}`) y **notificación push** del navegador para celulares.
- SMS y WhatsApp quedan como conectores de la Fase 1 (una operación de envío del proveedor), sin código nuevo.
- Destinatarios: el usuario asignado, un usuario fijo, los miembros de un equipo o un rol.
- **Escalamiento:** una regla programada (ya existen las reglas por cron) que, sobre registros con el plazo vencido y sin atender, avisa a un nivel superior. Depende de la Fase 3 (ya hecha).
- Piezas probables: tabla `xplaya_notification` (usuario, mensaje, enlace al registro, leído), `Access/Notification/`, `ActionType::Notify`, `Command/` para el envío de correos con la misma cola y reintentos que `xplaya_outbound_call`, vista `/notifications`.
- Decisiones por tomar: proveedor de correo (SMTP propio o servicio), retención de avisos, si un aviso interno puede tener botones de acción (reutilizar los botones de acción de las tareas).

## Fase 5 — Uso en terreno

**Hecha en parte (docs/125): ubicación, cámara, PWA instalable, orden y filtros del listado.** Deuda técnica: guardar sin conexión y notificaciones push. Las vistas móviles se descartaron. El diseño original sigue abajo.

**Objetivo:** que quien está en la calle pueda atender y registrar desde el celular.

- ~~Layouts «detalle móvil» y «lista móvil»~~: descartados.
- Campo de archivo con cámara del celular (`capture`) y varias fotos por registro (entidad hija con relación uno a muchos, ya soportada).
- PWA instalable; evaluar una cola sin conexión simple para fotos y cambios de estado.
- Filtros por campo y orden configurable en el listado (hoy solo búsqueda de texto).
- Campo de ubicación (latitud y longitud) con «usar mi posición» y enlace a un mapa.

## Fase 6 — Asignación más inteligente

- `lookup()` con orden y criterio: «el de menor carga», «el más reciente», «el más cercano» (distancia entre coordenadas; depende del campo de ubicación de la Fase 5).
- Función `count()` de registros relacionados dentro de las reglas, para repartir por carga.
- Cupos: regla que impida asignar más allá de la capacidad (hoy se puede aproximar con una condición sobre un campo calculado).

## Fase 7 — Seguridad y cierre de contrato

- Registro de **accesos** (inicios de sesión y, opcionalmente, lecturas de registros sensibles) dentro de la vista de actividad.
- Comando de **entrega y cierre**: exportar todos los datos y archivos de una instancia y generar un certificado de eliminación de lo que se borre (hoy solo existe la anonimización).
- Informes descargables: CSV o PDF del resultado de un informe o tablero.
- Revisión del uso de conectores: lista de destinos permitidos por instancia como opción más estricta que la defensa actual contra redes internas.

## Fase 8 — Pruebas y proceso

- Un caso de ejemplo completo («alertas y cupos») como plan de Setup IA, ejecutado contra una base real, para que sirva de prueba de regresión.
- Endpoint de salud y guía de monitoreo para respaldar un compromiso de disponibilidad.
- Pruebas de integración de conectores, importación y medida de minutos en el entorno con MariaDB.

## Orden sugerido

1. Cerrar las deudas de arriba (verificación real).
2. Fase 4 (avisos): es lo que más depende de lo ya construido y lo que más pide un proyecto de alertas.
3. Fases 5 y 6 según el cliente; la 6 usa la ubicación de la 5.
4. Fases 7 y 8 antes de una entrega formal.
