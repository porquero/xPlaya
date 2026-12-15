# 125 — Uso en terreno (Fase 5, primera parte)

Que quien está en la calle pueda atender y registrar desde el celular.

## Hecho

- **Campo Ubicación** (formato `location` de un texto corto, «Ubicación (latitud y longitud)» en «Agregar campo»; `location` en Setup IA). Guarda `latitud,longitud` en grados decimales y valida el rango (latitud ±90, longitud ±180). En el formulario trae el botón **«Usar mi posición»** (GPS del dispositivo; pide el permiso del navegador) y en el detalle y el listado es un enlace al mapa.
- **Cámara en el campo Archivo:** junto al selector de archivo, el botón **«Tomar foto»** abre la cámara trasera del celular y sube la foto por el mismo camino que cualquier archivo (mismos límites y permisos). Varias fotos por registro = entidad hija con relación uno a muchos, ya soportada.
- **PWA instalable:** `/manifest.webmanifest` y `/service-worker.js` (públicos, sin datos). Chrome/Edge ofrecen «Instalar»; en iPhone, «Añadir a pantalla de inicio». El worker **no guarda nada en caché**: cada página y cada guardado van al servidor; sin conexión muestra una página «Sin conexión» con «Reintentar». El ícono es el favicon de la instancia (ver límites).
- **Listado: orden y filtros por columna.** Un clic en el título de una columna ordena (otro clic invierte); «Filtrar por columna» filtra por igualdad exacta sobre las columnas del listado. Orden, filtros y búsqueda se conservan al paginar. Solo se aceptan las columnas que el listado ya muestra.

## Límites y pendientes

- **Deuda técnica — guardar sin conexión** (cola de fotos y cambios de estado): no está; es la parte de mayor riesgo (conflictos al sincronizar) y conviene decidirla con un caso real. Hoy sin red no se guarda nada.
- **Vistas móviles:** descartadas por decisión; las pantallas ya son responsivas (Tabler).
- **Ícono de instalación:** se usa el favicon cargado en la marca (no existe un isotipo aparte). Chrome prefiere PNG de 192 y 512 px: si no ofrece instalar, subir un favicon PNG cuadrado de 512 px.
- **Filtros:** igualdad exacta, sin rangos ni «contiene»; sin guardar filtros por usuario.
- **Deuda técnica — notificaciones push** (diferidas desde la Fase 4): necesitan claves VAPID y un servicio de envío; el service worker ya existe como base.
- Probado con pruebas de unidad (validación de ubicación); no probado en un celular real ni contra MariaDB.

Piezas: `Access/Meta/FieldFormat.php` (`Location`), `Access/RowMapper.php`, `Http/Controller/PwaController.php`, `Http/Controller/EntityListPageController.php` (`sort`/`dir`/`f`), `Resources/views/{base,entity/list,entity/detail,entity/_form_fields}.html.twig`, `backend/assets/app.js`, `database/migraciones/125-uso-en-terreno.sql` (solo etiquetas).
