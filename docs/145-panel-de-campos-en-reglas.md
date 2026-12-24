# 145 - Panel de campos en el editor de reglas

Junto al editor de acciones, un panel lista los campos de la entidad y de sus relaciones: se elige un campo y luego la acción a insertar, o se copia su nombre. Las acciones que no necesitan campo quedan sobre el editor. Datos: `Http/AutomationFieldPalette.php`; pantalla: `admin/automations/_field_panel.html.twig`.

Quedan fuera las relaciones polimórficas (hay que indicar la entidad a mano) y la de equipos.

Base existente: `database/migraciones/145-panel-de-campos-en-reglas.sql` (solo etiquetas).
