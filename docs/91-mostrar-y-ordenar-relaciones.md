# 91 — Mostrar/ocultar y ordenar los paneles de relaciones

En `layout/relations` de la entidad padre, cada relación con panel de
registros relacionados gana dos opciones, además de los botones (docs/72):

- **Mostrar:** si el panel aparece en la parte inferior del detalle (por
  defecto sí). Ocultarlo es solo de presentación, no cambia permisos.
- **Orden:** flechas subir/bajar; el orden guardado rige en el detalle. Las
  relaciones sin posición quedan al final, en su orden natural.

Se guarda en `xplaya_relation_button_layout` (`visible`, `sort_position`);
SQL en `database/migraciones/91-mostrar-y-ordenar-relaciones.sql`.
`RelationDefinition::$visible`/`$position` viajan por `EntityMeta`, y
`EntityDetailPageController::relatedSections()` filtra y ordena. Una fila
con todo por defecto sigue borrándose.
