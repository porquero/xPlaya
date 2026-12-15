# 122 — Importación de registros desde CSV (Fase 2)

> Ejemplos genéricos (albergues y cupos); no corresponden a ningún cliente.

## 1. Qué hace

En el listado de una entidad, el botón **Importar** (solo con el permiso global `import`) carga registros desde un archivo CSV. Cada fila pasa por `DataAccess` como la persona que importa: mismos permisos, validaciones, fórmulas y reglas que un registro escrito a mano. Una fila con error se informa (con su número de fila de la planilla) y se omite; el resto se carga. **No es todo o nada.**

## 2. Reglas

- **Encabezados:** la primera fila. Cada uno se asocia a un campo por su nombre visible o su nombre lógico, sin distinguir mayúsculas ni tildes. Un encabezado sin campo se ignora y se lista en el resultado. «Descargar plantilla» entrega un CSV con los encabezados esperados.
- **Campos admitidos:** los que la persona puede llenar al crear. Archivos y matrices no se importan.
- **Celda vacía:** nunca borra un valor ni se envía.
- **Valores:** Lista acepta el nombre visible o el código; Sí/No acepta `sí/no/1/0/true/false`; fechas `31-12-2026`, `31/12/2026` o `2026-12-31` (con hora opcional); decimales `1.234,50` o `1234.50`.
- **Archivo:** UTF-8 (con o sin BOM; si no es UTF-8 válido se lee como Windows-1252), separador `;`, `,` o tabulador detectado en la primera línea. Máximo 5000 filas y 5 MB por archivo.
- **Campo que identifica el registro (opcional):** si se elige, cada fila busca un registro con ese valor: lo actualiza, o lo crea si no existe. Cargar dos veces el mismo archivo no duplica. Dos registros con el mismo valor son un error de esa fila. La búsqueda usa los permisos de quien importa: una persona que no puede leer los registros existentes crearía duplicados, así que debe importar con un rol que los lea y edite.
- **Permiso `import`:** global, sí/no, sin rol por defecto. Se activa por rol en `/admin/permissions`.

## 3. Piezas

- `Access/Import/CsvImporter.php` (lectura, asociación de columnas, conversión de valores y recorrido por `DataAccess`) e `ImportReport.php`.
- `Http/Controller/EntityImportPageController.php` (`/entities/{type}/import`) y `EntityImportTemplateController.php` (`.../import/template`).
- `Resources/views/entity/import.html.twig`; botón en `entity/list.html.twig` (`canImport` en `EntityListPageController`).
- `GlobalPermission::Import` (aplicado).
- Migración `database/migraciones/122-importacion-de-csv.sql` (solo etiquetas en inglés; sin cambios de esquema).

## 4. Qué no hace todavía (queda para una ronda siguiente)

- **Validar sin guardar** (ensayo): requiere ejecutar el lote dentro de una transacción que se deshaga, y hoy la transacción vive dentro de `DataAccess` por registro.
- **Deshacer una importación:** requiere marcar cada registro con el lote que lo creó.
- **Elegir a mano la asociación de columnas** (hoy es por nombre) y **relaciones por nombre** (hoy una relación se importa con el id).
- **Importar en segundo plano** archivos de más de 5000 filas.

## 5. Pruebas

`tests/Unit/Access/CsvImporterTest.php` (lectura, codificaciones, asociación, conversión de valores, filas rechazadas, clave que actualiza sin duplicar). Falta una prueba de integración con MariaDB (permisos reales por fila y fórmulas al importar).

## 6. Para verificar a mano

1. Activa `import` en un rol y entra con un usuario de ese rol; en un listado aparece «Importar».
2. Descarga la plantilla, agrega 3 filas (una con un valor inválido) e importa: 2 creadas, 1 rechazada con su número de fila.
3. Elige un campo identificador y vuelve a importar el mismo archivo: 0 creadas, filas actualizadas.
4. Sin el permiso `import`, `/entities/{type}/import` responde 403.
