# 92 — Un solo concepto: "solo lectura" (se elimina `is_computed`)

Había dos marcas con el mismo efecto para quien usa el sistema: `read_only`
(editable desde "Editar campo") e `is_computed` (solo se ponía al crear un
campo Moneda o a mano en la base, sin pantalla). Un administrador que veía un
campo bloqueado no podía saber por qué ni cambiarlo.

- **Modelo:** se quita `FieldDefinition::$computed` y la columna
  `is_computed`. Un campo calculado es un campo `read_only = 1` que además
  aparece como destino en la fórmula de la entidad. La escritura de la
  fórmula, de las reglas y de las automatizaciones no cambia: el actor
  Sistema está exento de `read_only` (`DataAccess::withoutReadOnly()`) y
  `applyComputedFields()` nunca pasó por `editableFields()`.
- **Campo Moneda:** el campo convertido nace con `read_only = 1`
  (`setFieldReadOnly()`), ya no con `markFieldComputed()`.
- **Dependencias:** un campo de solo lectura solo puede ser destino del
  efecto "visible" (mostrar/ocultar); "obligatorio" y "solo lectura" se
  rechazan, con mensaje claro. Antes un campo calculado no admitía ninguno.
- **Reglas automáticas:** ya no se excluyen los campos de solo lectura como
  destino de una regla (es justo para lo que sirven); si una fórmula escribe
  el mismo campo, la fórmula manda al guardar.
- **Administración:** la tabla de campos de la entidad marca "Solo lectura"
  y, si la fórmula lo llena, "Calculado por la fórmula" con enlace a esa
  pantalla; "Editar campo" avisa lo mismo bajo el interruptor.
- **Setup IA:** el plan y su instantánea usan `readOnly` en vez de
  `computed`; `setFieldReadOnly` ahora se refleja en la simulación.
- **Migración:** `database/migraciones/92-quitar-is-computed-usar-read-only.sql`.
  El `UPDATE` previo es repetible; el `DROP COLUMN` no, y va después.
