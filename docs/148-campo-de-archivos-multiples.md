# 148 — Campo de archivos múltiples

Tipo de campo nuevo, `FieldType::Files` («Archivos múltiples»). El campo «Archivo» no cambia.

## Decisiones

- **Misma tabla de archivos.** Cada archivo sigue siendo una fila de `xplaya_file`; la columna del
  campo (`TEXT`) guarda los ids separados por comas, en el orden en que se agregaron (`Access/Meta/FileList.php`).
  No hay cambio de esquema ni migración.
- **Máximo 20 archivos por campo y registro.** El tamaño y los tipos permitidos son los de Configuración general.
- **Mismas reglas de seguridad.** Solo se aceptan ids subidos para ese campo por quien guarda, o ya
  adjuntos a ese registro; un id ajeno rechaza el guardado completo. Descargar exige leer el registro y el campo.
- **Quitar un archivo** lo marca borrado; `xplaya:files:purge` elimina sus bytes, como en «Archivo».
- **API:** el valor es el texto `id1,id2` (también se acepta una lista al escribir). La API externa no sube archivos.

## Dónde se ve

Formulario (selector múltiple y «Tomar foto»), detalle (un enlace por archivo), listado y exportación
(nombres separados por comas), panel de relacionados (cantidad). Setup IA lo conoce como `files`.
No participa en la importación CSV, las plantillas de impresión, los informes ni las reglas de selección,
igual que «Archivo».
