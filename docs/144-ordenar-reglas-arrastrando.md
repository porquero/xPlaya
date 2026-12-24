# 144 - Ordenar reglas arrastrando

En el listado de reglas, las filas de un grupo se arrastran desde su agarre y el orden se guarda con «Aplicar orden», en el título del grupo (`Http/Controller/AutomationReorderController.php`, `AutomationAdministrator::reorder()`). No se mueve una regla a otro grupo ni entre atómicas y eventuales. Las flechas siguen para cambios puntuales.

Base existente: `database/migraciones/144-ordenar-reglas-arrastrando.sql` (solo etiquetas).
