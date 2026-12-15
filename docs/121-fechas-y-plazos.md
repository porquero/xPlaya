# 121 — Tiempo y plazos (Fase 3)

> Los ejemplos son genéricos (alertas con plazo de respuesta); no corresponden a ningún cliente.

## 1. Qué resuelve

Plazos de respuesta («creada + 30 minutos»), vencimientos y tiempos de respuesta medibles, sin trucos de contadores. Dos piezas:

1. **Funciones de fecha** en fórmulas y reglas.
2. **Medida de informe** «Promedio de minutos entre dos fechas».

No cambia el esquema ni hay migración de estructura (las etiquetas en inglés van en la migración 122).

## 2. Funciones de fecha

| Función | Resultado |
|---|---|
| `addMinutes(fecha, n)`, `addHours(fecha, n)` | fecha con hora, `n` minutos/horas más (negativo resta) |
| `addDays(fecha, n)` | `n` días más; una fecha sola sigue siendo fecha |
| `diffMinutes(desde, hasta)` | minutos enteros; negativo si `hasta` es anterior |
| `diffDays(desde, hasta)` | días de calendario, sin mirar la hora |

Decisiones:

- **Nunca lanzan error.** Una fecha vacía o ilegible da vacío, porque un campo opcional sin valor es el estado normal de un registro nuevo (mismo criterio que las funciones de texto).
- **Un solo lugar:** el comportamiento vive en `Access/Text/DateOps.php` (PHP puro) y `Infrastructure/Formula/ComputedFieldFunctions.php` solo las registra. Como las reglas evalúan con el mismo evaluador, valen también en condiciones y valores de una regla.
- **Zona horaria del servidor**, la misma de `now()`.
- Las plantillas de impresión no las exponen (su sandbox es cerrado); se pueden calcular antes en un campo y mostrar ese campo.

Ejemplo de una entidad `Alerta`:

```
venceAt: addMinutes(creadaAt, 30)
minutosRespuesta: diffMinutes(creadaAt, atendidaAt)
atrasada: atendidaAt != null and diffMinutes(venceAt, atendidaAt) > 0
```

## 3. Medida de informe

`MeasureFunction::AvgMinutes` (`avgMinutes`): promedio de minutos entre un campo de inicio (`fromField`) y uno de término (`field`), ambos Fecha o Fecha y hora. En SQL es `AVG(TIMESTAMPDIFF(SECOND, inicio, fin) / 60)`; los registros a los que les falta una de las dos fechas no cuentan en el promedio (no lo bajan). Admite el filtro de la medida (p. ej. solo prioridad alta).

- `Access/Query/AggregateMeasure.php`: parámetro final `fromField`.
- `Access/DataAccess.php::aggregateMeasures()`: valida y resuelve las dos columnas con el mismo control de campos legibles que `sum`/`avg`.
- `Infrastructure/Persistence/DbalEntityGateway.php::measureExpression()`.
- `Access/Dashboard/ReportDefinition.php` (se guarda en el JSON del informe; los informes ya guardados no cambian), `Http/ReportFormParser.php`, `Admin/ReportAdministrator.php` (validación) y `Resources/views/admin/reports/form.html.twig`: un selector «Fecha de inicio» que solo cuenta para esta función.
- El resultado es un número de minutos; el nombre de la medida debe decirlo (p. ej. `MinutosDeRespuesta`).

## 4. Pruebas

`tests/Unit/Infrastructure/Formula/ComputedFieldDateFunctionsTest.php` (funciones, a través del evaluador real) y `tests/Unit/Http/ReportFormParserTest.php` (la medida viaja por el formulario y el JSON). La consulta SQL de la medida solo se puede probar contra MariaDB: ver el guion de verificación.

## 5. Para verificar a mano

1. En una entidad con dos campos Fecha y hora, escribe una fórmula `minutos: diffMinutes(inicio, fin)` y comprueba el valor al guardar.
2. Crea un informe de tipo contador con la medida «Promedio de minutos entre dos fechas» sobre esos dos campos y compara con el cálculo a mano de 3 registros; agrega uno sin fecha de término y comprueba que no cambia el promedio.
