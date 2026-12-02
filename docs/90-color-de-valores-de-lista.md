# 90 — Color en los valores de un campo Lista

Cada valor del catálogo de un campo Lista (`xplaya_field_enum_value`) puede
llevar un color opcional, solo de presentación.

- **Dato:** columna `color VARCHAR(7) NULL` (`#rrggbb`, minúsculas). SQL en
  `database/migraciones/90-color-de-valores-de-lista.sql` (no idempotente).
- **Opciones:** cinco predefinidos (azul, verde, amarillo, rojo, gris —
  `Access/Meta/EnumColor::PRESETS`) o uno personalizado en hexadecimal.
  `EnumColor::normalize()` valida; un hex inválido rechaza todo el guardado.
- **Guardado:** `SchemaSynchronizer::addEnumValue()` y `saveEnumValues()`
  reciben el color; mismo criterio todo-o-nada y de "solo escribe lo que
  cambió" que las etiquetas.
- **Pantalla "Valores":** selector por fila y para el valor nuevo; un único
  "Guardar".
- **Visualización:** el listado y el detalle pintan el valor como insignia
  con ese color (`enumColors`, texto blanco u oscuro según contraste). El
  formulario, la exportación y los campos con entidad fuente no cambian.
