# Campo Sí / No mostrado como icono

Un campo Sí / No puede verse como casilla (por defecto) o como un icono
apagado/encendido: estrella, corazón, bandera o marcador. Es solo
presentación: se guarda el mismo sí/no, y filtros, reglas, API, importación,
exportación e impresión no cambian.

- Se elige en "Presentación", al crear o editar el campo; se puede cambiar
  cuando se quiera (`field_definition.bool_icon`, sin tocar la columna del dato).
- El icono se ve en el formulario (un clic lo alterna), el detalle, el listado
  y las tablas de registros relacionados.
- En listado, detalle y tablas de registros relacionados un clic lo alterna y
  guarda (`POST /entities/{type}/{id}/toggle`), si la persona puede editar ese
  campo de ese registro; si no, o si el registro está bloqueado, es de solo
  vista. El guardado es una edición normal: corren reglas y fórmulas. Lo demás
  de la pantalla no se refresca.
- El selector de registros relacionados, la columna de un registro relacionado
  (`cliente.favorito`) y la exportación siguen mostrando Sí / No.
- Setup IA todavía no lo configura.
