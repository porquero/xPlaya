# 97 — Búsqueda recordada en el listado y botones de la regla arriba

## Búsqueda recordada

El cuadro de búsqueda del listado de una entidad (`/entities/{type}?q=`) ya no
se pierde al salir de la pantalla. Quien busca algo y vuelve —incluso días
después— encuentra la búsqueda puesta; solo la quita quien pulsa "Limpiar" o
envía el cuadro vacío.

- Se guarda en una cookie por usuario y por entidad (`xplaya_q_<hash>`, un
  año, `HttpOnly`, `SameSite=Lax`), escrita por `EntityListPageController`.
  No hay tabla ni migración.
- `q` presente (aunque vacío) manda: si trae texto, lo guarda; si viene vacío,
  borra la cookie. `q` ausente repone el valor guardado.
- "Limpiar" enlaza con `q=` vacío a propósito; sin eso el listado repondría la
  búsqueda al instante.
- Alcance: el listado genérico de entidades, que incluye las entidades de
  administración (Role, User, Label, Parameter…). Las demás pantallas de
  administración no tienen cuadro de búsqueda.
- Contrapunto: la búsqueda queda en el navegador, no sigue al usuario a otro
  equipo. Guardarla en base de datos daría eso, a costa de una tabla y una
  escritura por búsqueda.

## Formulario de regla automática

`admin/automations/form.html.twig` pone sus botones como el editar de una
entidad: "Volver" a la izquierda y "Guardar" a la derecha, arriba y fijos al
desplazarse (`sticky-form-actions`). El "Cancelar" de abajo desaparece.
