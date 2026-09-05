# 16 — Toggle de tema claro/oscuro

Pedido de Cristian sobre docs/15: agregar un botón para intercambiar
modo oscuro. Tabler (MIT, ya integrado en docs/15) soporta modo oscuro
de forma nativa vía el atributo `data-bs-theme` de Bootstrap 5.3 — no
hizo falta ninguna librería nueva ni tocar `bin/console importmap:require`
de nuevo. Cero cambios de PHP.

## 1. Cómo funciona

- **`data-bs-theme` va en `<html>`**, no en `<body>` — es lo que Bootstrap
  5.3 (y por lo tanto el CSS/JS de Tabler, que lo trae compilado adentro)
  lee para decidir la paleta de colores de toda la página.
- **Valor inicial, sin parpadeo (flash)**: `base.html.twig` tiene un
  `<script>` inline, colocado ANTES de `{{ importmap('app') }}` (o sea,
  antes de que el navegador pida el CSS de Tabler). Lee
  `localStorage.getItem('xplaya-theme')`; si nunca se guardó nada, cae a
  `prefers-color-scheme` del sistema operativo/navegador. Este orden
  importa: si el atributo se pusiera después de que llegó el CSS, se ve
  un flash del tema por defecto antes de saltar al guardado (problema
  documentado y sin solución oficial en el propio repo de Tabler:
  github.com/tabler/tabler/discussions/2484 — la resolución que se usó
  acá, script inline lo más arriba posible del `<head>`, es la que
  recomienda Bootstrap y la que ese mismo hilo termina sugiriendo).
- **El botón** vive en `_app_layout.html.twig`, en la topbar, al lado de
  "Cerrar sesión" — un solo `<button id="theme-toggle">` con dos íconos
  de Tabler Icons superpuestos (`ti-moon` / `ti-sun`); cuál de los dos se
  ve lo decide una regla CSS en `app.css` según el `data-bs-theme` actual
  (luna visible en modo claro invitando a pasar a oscuro, sol visible en
  modo oscuro invitando a volver a claro) — no hace falta JS para eso,
  solo para el click.
- **El click**, en `app.js`: lee el `data-bs-theme` actual de `<html>`, lo
  invierte, lo vuelve a escribir, y guarda el valor nuevo en
  `localStorage` bajo la clave `xplaya-theme`. Persiste por navegador
  (no es una preferencia de usuario en la base de datos — no existe ese
  concepto todavía en el motor).

## 2. Qué NO cambió

- El sidebar (`<aside class="navbar-vertical" data-bs-theme="dark">`)
  sigue siempre oscuro, sin importar el toggle. No es una inconsistencia:
  es la variante "vertical-dark" que trae Tabler de fábrica (el sidebar
  oscuro es una elección de diseño independiente del tema del cuerpo de
  la página, tal cual se ve en la demo oficial de Tabler).
- **`login.html.twig` no tiene el botón** (no extiende `_app_layout.html.twig`,
  ver docs/15 §3) pero SÍ respeta el tema guardado o el del sistema
  operativo, porque el script inline vive en `base.html.twig`, que login
  sí extiende. O sea: si Cristian ya eligió oscuro en el dashboard, el
  login también se ve oscuro la próxima vez.
- Nada de `Access/`, `Schema/`, ni controladores tocado.

## 3. Verificación sugerida

Entrar al dashboard, tocar el botón de la topbar (luna/sol) y confirmar
que toda la página cambia de paleta al instante, sin parpadeo. Recargar
la página (F5) y confirmar que el tema elegido se mantiene. Cerrar
sesión, volver a loguearse, y confirmar que el login ya aparece con el
tema elegido. Si algo vuelve siempre a claro al recargar, revisar la
consola del navegador por errores de `localStorage` (algunos navegadores
lo bloquean en pestañas privadas/incógnito — en ese caso el toggle sigue
funcionando dentro de la sesión, solo no persiste entre recargas).
