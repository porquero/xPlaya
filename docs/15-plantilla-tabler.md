# 15 — Plantilla visual: Tabler

Decisión de Cristian, después de comparar opciones (gratis sin build vs.
pagas vs. EasyAdminBundle como referencia): **Tabler**
(https://tabler.io, MIT, https://github.com/tabler/tabler). Reemplaza el
CSS mínimo hecho a mano de docs/13 en todas las pantallas — login,
dashboard, y el Entity Manager de docs/14 — sin tocar una línea de
`Access/`, `Schema/` ni ningún controlador PHP. Esto es una ronda de
plantilla, no de arquitectura ni de motor.

## 1. Por qué Tabler entre las opciones evaluadas

Se comparó contra CoreUI, AdminLTE, Sneat, Volt, Material Dashboard, SB
Admin 2, Argon (gratis) y Metronic, Materio, Berry (pagas), además de
mirar EasyAdminBundle como referencia de qué UI/UX ofrece un admin-CRUD
oficial de Symfony. Motivos concretos de Tabler frente al resto:

- **MIT, sin costo.**
- **Verdaderamente sin build.** Se inspeccionó el paquete `@tabler/core`
  publicado en npm directamente (no solo su documentación): `dist/css/
  tabler.min.css` y `dist/js/tabler.min.js` vienen compilados y listos
  para servir — no hace falta compilar Sass. La mayoría de las
  alternativas gratuitas (CoreUI, Material Dashboard, SB Admin 2, y Volt
  con más de 5 años sin release) exigen `npm install && npm run build`
  para llegar a un CSS usable, lo cual choca directo con la decisión de
  docs/13 de no tener Node en el pipeline.
- **Activamente mantenido.** Versión 1.5 corriente al momento de esta
  ronda, con Bootstrap 5.3 embebido en su propio JS compilado (no hace
  falta cargar Bootstrap aparte — se verificó inspeccionando el bundle:
  las clases `Modal`, `Dropdown`, `Collapse`, etc. están inlineadas ahí
  mismo).
- **EasyAdminBundle quedó descartado como base**, no por calidad sino por
  arquitectura: genera y controla su propia sección de admin (rutas,
  controladores, capa de Twig) pensada para configurarse sobre entidades
  Doctrine — adoptarlo de lleno implicaría reemplazar el Entity Manager
  de docs/14 (que corre sobre `DataAccess`, sin ORM) en vez de vestirlo.
  Se usó solo como referencia visual de qué se espera de un admin-CRUD
  Symfony maduro.

## 2. Cómo se integra sin Node: `importmap:require`

AssetMapper soporta traer CSS de un paquete npm de la misma forma que
JS: `importmap:require` baja el archivo real desde jsDelivr (HTTPS
saliente en el momento de correr el comando, nada en runtime) y lo deja
en `backend/assets/vendor/` (agregado a `.gitignore` en esta ronda — son
archivos de terceros, no código propio). Ningún paso pasa por Node/npm,
todo es PHP/Composer.

**Cristian tiene que correr esto una vez, desde `backend/`, antes de
probar cualquier pantalla:**

```
php bin/console importmap:require @tabler/core/dist/css/tabler.min.css
php bin/console importmap:require @tabler/core/dist/js/tabler.min.js
php bin/console importmap:require @tabler/icons-webfont/dist/tabler-icons.min.css
```

Esto reescribe `backend/importmap.php` solo (agrega las tres entradas) y
descarga los archivos correspondientes a `backend/assets/vendor/` — no
hace falta editarlo a mano, y no lo toqué en esta ronda para no pisarle
el trabajo al comando real.

`backend/assets/app.js` ya quedó con los tres `import` (ver el archivo) —
apenas corran esos comandos, `{{ importmap('app') }}` en el layout
empieza a emitir el `<link>`/`<script type="module">` correctos solos.
No hace falta `import 'bootstrap/...'` aparte: el JS de Tabler ya lo trae
adentro (sección 1) — cargarlo dos veces duplicaría los componentes.

## 3. Qué cambió en las plantillas

- **`base.html.twig`**: se achicó a lo mínimo (doctype/head/body +
  `{{ importmap('app') }}`) — ya no tiene los mensajes flash, que se
  movieron al layout de abajo.
- **`_app_layout.html.twig` (nuevo)**: el shell de Tabler para todo lo
  que está detrás del login — sidebar vertical oscura (`navbar-vertical`)
  con Cuentas/Contactos/Tareas a mano (mismo límite que ya tenía
  `dashboard/index.html.twig`, docs/14 §6: no hay todavía una forma de
  listar "qué entidades existen" desde la UI), topbar con el título de
  la página y "Cerrar sesión", y el área de contenido con los mensajes
  flash como alerts de Tabler. Expone tres bloques para que cada página
  los llene: `page_title`, `page_actions`, `content`.
- **`login.html.twig`**: NO extiende el nuevo layout — usa el patrón
  "auth" propio de Tabler (`page page-center`, tarjeta centrada), porque
  antes de loguearse no hay nada que navegar.
- **`dashboard/index.html.twig`**: extiende el layout nuevo; los links a
  Account/Contact/Task pasaron de una lista de texto a tarjetas
  clickeables (`card-link`, la única clase custom que se agregó en
  `app.css` — Tabler no trae una variante de tarjeta pensada para ser un
  `<a>` entero).
- **`entity/list.html.twig`**: tabla dentro de una `card` (`table
  table-vcenter card-table`), badges de Tabler para los booleanos (verde
  "Sí" / rojo "No"), estado vacío con el componente `.empty` de Tabler, y
  paginación con `.pagination`/`.page-item` en vez de simples links.
- **`entity/detail.html.twig`**: pasó de una `<dl>` a bruta a el
  componente `.datagrid` de Tabler (pensado justo para pares
  etiqueta/valor), con los mismos badges de boolean.
- **`entity/new.html.twig` / `edit.html.twig` / `_form_fields.html.twig`**:
  formularios con `form-label`/`form-control`/`form-select`/`form-check`
  de Tabler. La lógica de qué widget usa cada `FieldType` (texto,
  textarea, decimal-como-texto, checkbox, datetime-local, select para
  `assignedUserId`) es la misma de `EntityFormFields` (docs/14 §3) — esto
  es puramente el marcado HTML alrededor, nada de PHP cambió.

## 4. Lo que no cambió

Ningún controlador, ninguna clase de `Http/`, ni `EntityFormFields`, ni
una sola línea del motor (`Access/`, `Schema/`). Todas las variables que
cada plantilla recibe son exactamente las mismas de docs/14. Esta ronda
es 100% Twig/CSS/JS.

## 5. Pendiente / fuera de alcance de esta ronda

- El menú de la izquierda sigue hardcodeado a Account/Contact/Task — un
  menú dinámico que liste "las entidades que existen" es trabajo futuro,
  ya anotado en docs/14 §6.
- ~~Sin tema oscuro configurable~~ — resuelto en docs/16.
- Iconos vía el webfont de Tabler Icons (`ti ti-*`), no como SVG inline —
  más simple de integrar con `importmap:require` y es el patrón que
  asume el marcado de Tabler por defecto.
- Sin favicon ni branding propio de Playa/xPlaya todavía — el navbar dice
  "xPlaya" en texto plano.
- Verificación pendiente de Cristian: correr los tres comandos de la
  sección 2, después recorrer login → dashboard → Account (lista, detalle,
  alta, edición, baja) para confirmar que todo se ve y funciona con
  Tabler cargado. Si algo tira error de JS en la consola del navegador o
  el CSS no carga, es señal de que `importmap:require` no bajó algo bien
  — pegame el error exacto.
