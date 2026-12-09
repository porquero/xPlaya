# 102 — Ayuda contextual (panel lateral por pantalla)

Estado: **implementado y verificado con pruebas**. Falta aplicar la migración
102 en la base real y mirarlo en el navegador (ver "Cómo probarlo").

Una ayuda es una guía breve de un proceso por la ruta más corta: qué hacer
primero, dónde ir y qué sigue. Se muestra en un panel lateral que ofrece la
pantalla en que está la persona. El contenido es dato (en español) y lo trae
una **semilla** que entrega cada vertical, o lo escribe a mano un administrador.

## Decisiones de diseño

1. **Tabla propia, no entidad del motor.** Igual que las plantillas de
   impresión (docs/98): `xplaya_help` y `xplaya_help_context`, con
   `HelpGatewayInterface` en `Access/Contract/` y `PdoHelpGateway` en
   `Infrastructure/Persistence/` (en `ConnectionIsolationPass::ALLOWED`). La
   ayuda se edita entera como YAML, no campo a campo, y no necesita ACL por
   fila; que no sea entidad es también lo que impide que el Entity Manager la
   renombre o borre sus campos.
2. **Ver la ayuda no es un permiso.** Lo decide el filtro `roles` de cada
   entrada (vacío = todos). Solo administrarla es un permiso global:
   `helpManage` (sí/no, aplicado). Un administrador (`isAdmin`) la administra
   sin necesitarlo. Contrapunto: un `help.view` explícito obligaría a
   configurar cada rol para algo que no es sensible.
3. **`roles` guarda ids de rol** (`role-admin`, `role-cashier`), no nombres:
   el rol de administración real del sistema es `role-admin`, y renombrar un rol
   no rompe la visibilidad. Borrar el rol sí la rompe (la entrada deja de verla
   quien solo la veía por ese rol).
4. **La clave de contexto se deriva de la ruta.** Las pantallas genéricas
   (`xplaya_entity_list`/`_new`/`_edit`/`_detail`) la sacan de `{type}`;
   crear y editar son la misma pantalla para la ayuda (`edit`). Una pantalla
   propia la declara con un default de ruta: `defaults: ['_help_context' =>
   'Dashboard.home']` (lo usa el dashboard). Sin listener: `Http\HelpPanel` lee
   los atributos de la petición.
5. **El panel se calcula al renderizar.** `Http\Twig\HelpExtension` expone
   `help_panel()`; el resultado va en un `<script type="application/json">` y
   el panel (JS vainilla en `backend/assets/app.js`) solo pinta, abre y cierra.
   Así "Todas las ayudas" y "Después: …" abren otra ayuda sin pedir nada. El
   texto de los pasos se convierte a HTML en el servidor (`HelpText`): primero
   se escapa todo y solo después se convierten `**negrita**`, `*cursiva*` y
   `` `código` ``, de modo que lo escrito nunca puede introducir otro marcado.
6. **Las tablas que no existen no tumban una página.** Si `xplaya_help` aún no
   existe (base sin migrar), `HelpPanel` devuelve nada y la pantalla abre sin
   botón.

## Entidad de ayuda (`xplaya_help`)

| Columna | Qué guarda |
|---|---|
| `help_key` | Identidad: slug (`a-z`, `0-9`, guiones), única, hasta 60 caracteres |
| `title`, `summary` | Título y una línea |
| `roles` | JSON: ids de rol; vacío = todos |
| `entry_contexts` | JSON: contextos declarados a nivel de la entrada |
| `steps` | JSON: lista ordenada de `{text, context?}` |
| `sort_order` | Orden entre ayudas |
| `next_key` | Clave de la ayuda que sigue (nullable) |
| `origin` | `seed` (vino de un archivo) o `custom` (creada a mano) |
| `seed_version` | Versión del archivo del que vino |
| `local_version` | Guardados manuales; 0 = sin ediciones |
| `is_active` | Activa o desactivada |

`xplaya_help_context(help_id, context)` guarda la **unión** de los contextos de
la entrada y los de cada paso, con índice por `context`: es la consulta de la
pantalla. Se reescribe en cada guardado. Sin claves foráneas (regla 8); el
borrado es lógico (`deleted = 1`, regla 9) y crear de nuevo una clave borrada
la revive.

## Claves de contexto

`<Entidad>.<vista>` con vista `list`, `edit` o `detail`; `<Entidad>.*` cubre las
tres. Más los **contextos especiales**, sin entidad: `Dashboard.home` hoy. La
lista se configura en `services.yaml` (argumento `$specialContexts` de
`Access\Help\HelpEntryValidator`).

## Resolución (servidor)

1. Entradas activas visibles para algún rol de la persona (quien administra la
   ayuda, o es administrador, ve todas).
2. De ellas, las que contienen la clave exacta de la pantalla.
3. Si no hay ninguna, las que contienen `<Entidad>.*`.
4. Orden: `sort_order`, luego clave.

Resultado vacío = no se dibuja el botón. Lo hace `Access\Help\HelpContextResolver`
(puro, sin base). En el panel, la primera ayuda coincidente va expandida y las
demás colapsadas; el paso "actual" es el **primero** cuyo contexto es el de la
pantalla (o, si no hay, el primero con el comodín de esa entidad), y se marca
"Estás aquí: paso N de M". "Después: …" solo aparece si la ayuda siguiente es
visible para esa persona. "Todas las ayudas" lista todo lo visible.

## Administración (`/admin/help`)

Detrás de `helpManage` o `isAdmin`; el servidor lo vuelve a comprobar en cada
endpoint. Listado (clave, título, roles, origen, versión semilla, ediciones,
estado), editor YAML (textarea monoespaciado), activar/desactivar, exportar a
YAML y borrar (se rechaza mientras otra ayuda siga con ella en `next`). Cada
guardado manual suma 1 a `local_version`; la clave no se puede cambiar. Las
entradas creadas a mano llevan `origin = custom`.

Validación (`Access\Help\HelpEntryValidator`, la misma para el editor y la
importación; informa **todos** los problemas, cada uno con su ayuda): YAML válido
y sin objetos (`Yaml::parse` sin las banderas que los crean), clave slug única,
`title` y `steps` presentes, contextos que nombran una entidad real con vista
válida o un contexto especial, roles que existen, `next` que apunta a una clave
existente, campos desconocidos rechazados (un error de tipeo no pasa en
silencio) y límites de tamaño (título 150, resumen 300, 30 pasos de hasta 500
caracteres, 30 roles).

## Importación de semilla

```
bin/console xplaya:help:import <archivo.yaml> [--dry-run] [--overwrite=<key>]...
```

Formato: una lista de entradas (ver `database/ejemplos/ayuda-semilla.yaml`),
cada una con `key`, `version` (obligatoria), `title`, `summary`, `roles`,
`contexts` (opcional), `sort_order`, `next` y `steps`.

Valida **todo** el archivo antes de escribir y aplica todo o nada (una
transacción). Por entrada, según lo que haya en la base con esa clave:

| Situación | Resultado |
|---|---|
| No existe | Se crea con `origin = seed`, `seed_version = version`, `local_version = 0` |
| `seed`, sin ediciones, `version` mayor | Se actualiza el contenido y `seed_version` |
| `seed` con ediciones locales, `version` mayor | Se conserva; "actualización disponible (version X > seed_version Y)" |
| Misma versión (o menor) | Sin cambios |
| `custom` con esa clave | Se conserva; se informa el conflicto |
| `--overwrite=<key>` | Reemplaza aunque tenga ediciones y deja `local_version = 0` (también convierte en `seed` una ayuda `custom`) |

Es idempotente. Lo que está en la base y falta en el archivo se informa y se
conserva. Al final: creadas, actualizadas, conservadas, sin cambios y errores.
`--dry-run` hace todo el cálculo y no escribe nada.

## Dónde está cada cosa

- Esquema: `database/schema.sql` (sección de ayuda) y
  `database/migraciones/102-ayuda-contextual.sql`.
- Dominio puro: `Access/Help/` (`HelpEntry`, `HelpStep`, `HelpContextKey`,
  `HelpContextResolver`, `HelpEntryValidator`, `HelpText`).
- Contratos: `Access/Contract/HelpGatewayInterface.php`,
  `HelpYamlCodecInterface.php` (la librería YAML solo vive en
  `Infrastructure/Help/SymfonyHelpYamlCodec.php`).
- Administración e importación: `Admin/HelpAdministrator.php`,
  `Admin/Help/HelpImporter.php`, `Command/ImportHelpCommand.php`.
- HTTP: `Http/HelpAccess.php`, `Http/HelpPanel.php`, `Http/Twig/HelpExtension.php`,
  `Http/Controller/Help*Controller.php`.
- Vistas: `Resources/views/_help_panel.html.twig`, el botón en
  `_app_layout.html.twig`, `Resources/views/admin/help/`.
- JS y CSS: `backend/assets/app.js` (final) y `backend/assets/styles/app.css`.

## Cómo probarlo

1. Aplicar `database/migraciones/102-ayuda-contextual.sql` a la base real (o, en
   una instalación nueva, `schema.sql` ya la trae).
2. `bin/console xplaya:help:import database/ejemplos/ayuda-semilla.yaml --dry-run`,
   y luego sin `--dry-run`. Repetirlo debe dar todo "sin cambios".
3. Entrar a la portada: aparece el botón "Ayuda" con "Por dónde empezar".
   En el listado de Cuentas aparece "Crear una cuenta" con el paso 1
   marcado; al abrir "Nuevo registro", el paso 2.
4. En `/admin/help` editar una ayuda, subir `version` a 2 en el archivo y volver
   a importar: debe avisar "actualización disponible" y no pisar tu cambio.
5. Para una cuenta no administradora, dar el permiso `Administrar la ayuda
   contextual` a su rol en `/admin/permissions/roles/{rol}`.

El menú "Ayuda" de Administración exige ser administrador (`requires_admin`);
quien tenga solo `helpManage` entra por la URL `/admin/help` o con un acceso
propio en el menú.

## Fuera de alcance (puntos de extensión)

Recorridos guiados con resaltado (Driver.js), modo práctica, progreso por
usuario, editor visual, generación desde Setup IA y estadísticas de uso. Los
puntos naturales: cada paso ya lleva `context` (un selector de elemento sería
otro campo del paso), y `HelpPanel` es el único lugar que arma lo que ve el
panel.

## Ayuda de las pantallas de administración

Los textos explicativos de las pantallas de administración (antes `form-hint` y avisos dentro de cada plantilla) viven ahora como ayuda contextual. Cada pantalla `xplaya_admin_<x>` tiene el contexto `Admin.<x>` (`Access/Help/AdminHelpContexts.php`, derivado de la ruta en `HelpPanel`), y la semilla `packages/xplaya-core/src/Resources/help/administracion.yaml` trae nueve ayudas por módulo, visibles para `role-admin`. Se carga con `bin/console xplaya:help:import packages/xplaya-core/src/Resources/help/administracion.yaml`. Se dejaron en la pantalla los avisos que son estado o advertencia (resumen vivo de una relación, avance de un cambio de tipo, la habilitación de personalización, el aviso de que los cambios de esquema no se deshacen).
