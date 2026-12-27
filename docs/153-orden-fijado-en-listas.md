# Orden fijado en la lista y la lista compacta

## Qué hace

- En **Layout / Lista** y **Layout / Lista compacta**, cada columna propia tiene un
  botón que alterna sin orden, ascendente y descendente. Hasta tres columnas; la
  prioridad es el orden en que se marcaron.
- El listado y la exportación usan ese orden. La tabla de registros relacionados
  usa el de la lista compacta.
- En el listado, quien mira puede ordenar por una columna (una sola, como antes).
  Su navegador lo recuerda (cookie por usuario y entidad) hasta pulsar **Orden por
  defecto**.
- Entre registros empatados se mantiene el orden de siempre: lo más reciente primero.

## Decisiones

- El orden se guarda en el mismo JSON de columnas del layout (`sort`,
  `sortPosition`), sin cambio de esquema.
- Solo se ordena por columnas que se muestran, nunca por campos de registros
  relacionados, matrices ni archivos.
- Quien no puede leer una columna fijada ve la lista ordenada sin ella.
- Setup IA no configura el orden; al redefinir columnas conserva el que siga
  aplicando.

## Limitaciones

- Una columna de relación ordena por el id del registro relacionado: agrupa los
  iguales, pero no los ordena por nombre.
- Un campo Lista ordena por el código guardado, no por la etiqueta.
