# 27 — Etiquetas administrables e idioma real

Pedido de Cristian: "Uso de labels, etiquetas para traducción o conceptos
según contexto" — evaluar si Symfony o algún bundle ya resuelve esto antes
de construir algo propio. Alcance final, aclarado en dos rondas:

1. **"Contexto"** = dentro del mismo idioma, un mismo concepto se nombra
   distinto según el rubro del cliente ("Descripción/Detalle,
   Cuenta/Cliente, Equipo/Vehículo").
2. Además, idioma real: la instancia tiene que poder mostrarse en más de
   un idioma, con un selector, no solo tener un vocabulario fijo.

## Evaluación

- `symfony/translation` liso (catálogos por archivo, uno por dominio ×
  locale): resuelve el idioma, pero seguiría siendo "editar una etiqueta
  es editar un archivo y redesplegar" — no lo que hace falta para que un
  administrador la corrija desde el navegador.
- `lexik/translation-bundle`: da justamente esa pantalla de administración
  sobre traducciones, pero depende de Doctrine ORM — que este proyecto no
  usa en ningún lado (`DataAccess`/`DbalEntityGateway` son DBAL liso,
  docs/00, docs/05). Traerlo solo para esto sería la primera dependencia
  de ORM del proyecto, por una sola pantalla que el motor ya sabe
  construir solo (ver más abajo).
- `symfonycasts/object-translation-bundle`: traduce VALORES de campos de
  entidades Doctrine ORM (ej. una descripción de producto en dos idiomas),
  no etiquetas de UI — no aplica a este problema, y también pide ORM.
- **Elegida (opción de Cristian): un catálogo propio, PDO liso,
  administrable por el CRUD genérico que el motor ya tiene** — exactamente
  el mismo patrón que `Role` (docs/22): una entidad definida en código
  (`Schema/Definition/LabelDefinition.php`), sin pantalla propia, con las
  cuatro pantallas List/Detail/New/Edit gratis.

## Por qué no `Symfony\Contracts\Translation\TranslatorInterface`

Symfony Translation compila y cachea un `MessageCatalogue` a un archivo
PHP por locale en `var/cache/{env}/translations/` fuera de modo debug, y
esa caché se invalida rastreando los mtimes de los ARCHIVOS que sus
loaders conocen. Una fuente respaldada por base de datos no tiene archivo
que rastrear — una etiqueta editada desde la pantalla de administración de
`Label` correría el riesgo real de no reflejarse sin un `cache:clear`
manual en producción. Eso rompe el objetivo central del pedido: que un
administrador corrija una etiqueta desde el navegador y la vea cambiar al
toque, igual que cualquier otro registro de este motor (docs/22; el mismo
motivo por el que `DbEntityMetaProvider`/`SchemaGateway` leen fresco en
vez de cachear el catálogo de esquema, docs/10 §7).

Por eso `LabelResolverInterface` es una interfaz propia, no
`TranslatorInterface` — ver su docblock para el razonamiento completo.

## Qué se construyó

**Tabla y entidad** (`database/schema.sql` sección 8, `seed_demo.sql`):
`xplaya_label` (`id`, `label_key`, `locale`, `label`, `created_at`,
`modified_at`, `deleted`, único por `label_key`+`locale`) y
`Schema/Definition/LabelDefinition.php`, registrada en `services.yaml`
igual que las otras seis entidades fijas — CRUD gratis, listada/editable
como cualquier otra. Sembrada en `xplaya_entity_type` con `is_custom = 0`
(fija en código, como `Role`) y con permiso completo para `role-admin` en
`seed_demo.sql` — mismo camino manual que `Role`, porque al ser
código-definida no pasa por el otorgamiento automático de docs/22
(`SchemaSynchronizer::createEntity()`).

`label_key` no lleva columna de "rubro" separada a propósito: cada
instancia de xPlaya ya es de un solo cliente (docs/00) — dos rubros
distintos son, sencillamente, dos instalaciones con dos `xplaya_label`
distintas. Lo único que sí necesitaba ser una dimensión real de la fila es
`locale`.

Convención de `label_key`, migrada del ejemplo de docs/04 §7
(`Resources/i18n/{locale}/Account.json`, nunca antes leído por ningún
mecanismo — ver su README, ahora actualizado para apuntar acá):
- `'Account'` — nombre singular de la entidad.
- `'Account.plural'` — nombre plural.
- `'Account.creditLimit'` — un campo O una relación puntual de esa
  entidad (comparten el mismo namespace de claves — muy poco probable que
  choquen, y si chocaran, sería incluso deseable que compartan traducción).

**Motor de resolución** (Symfony-free, `Access/`):
- `Access\Contract\LabelGatewayInterface` — puerto de solo lectura,
  `findAll(locale): array<label_key, label>`, mismo patrón que
  `PermissionGatewayInterface`.
- `Infrastructure\Persistence\PdoLabelGateway` — PDO liso, con la misma
  memoización por-request que `PdoPermissionGateway` (una consulta por
  locale realmente usado en la página, no una por etiqueta).
- `Access\Contract\LabelResolverInterface` / `Access\LabelResolver` —
  cadena de fallback: locale pedido → locale default de la instancia →
  `$default` que da el llamador. Vive en `Access/` (no en `Infrastructure/`)
  por el mismo motivo que `ScopeResolver`: solo compone otra interfaz de
  `Access\Contract`, así que no necesita — y deptrac no dejaría — vivir en
  una capa que `Access` no puede importar.

**Capa Http**:
- `Http\LocaleContext` — el idioma activo de la sesión (`RequestStack`),
  con fallback al `default_locale` de la instancia cuando no hay sesión
  (consola) o el valor guardado ya no está entre los disponibles.
  Configuración nueva, `xplaya_core.available_locales` (default `['es_ES',
  'en_US']`), junto al `default_locale` que ya existía desde docs/04 pero
  que hasta ahora nadie leía.
- `Http\Labels` — punto único que junta resolver + contexto de idioma +
  el `humanize()` que antes vivía duplicado dentro de
  `EntityFormFields` (ahora inyecta `Labels` en vez de tener su propio
  método privado). `Labels::field()`/`entity()`/`entityPlural()` cubren
  los tres casos de uso; `resolve()` es el genérico que usa la extensión
  de Twig.
- `Http\Twig\LabelExtension` — primera `Twig\Extension` del motor.
  Expone `label(key, default = null)`, `current_locale()` y
  `available_locales()` a cualquier plantilla.
- `Http\Controller\LocaleSwitchController` — `GET /locale/{locale}`,
  guarda el idioma en sesión y vuelve a la página de origen (`Referer`).
  Mismo espíritu que el toggle de tema claro/oscuro
  (`backend/assets/app.js`), pero resuelto en el servidor porque las
  etiquetas se arman al renderizar Twig, no en el navegador.

**Plantillas tocadas**: títulos y nombres de columna en
`entity/{list,detail,edit,new}.html.twig` (antes mostraban el `type`/
`field`/`column` técnico tal cual — el datagrid de `detail.html.twig` en
particular no pasaba por ningún tipo de humanización), el nombre de cada
sección de relacionados y el título del modal de picker en
`detail.html.twig`, los cuatro links de entidad fija más "Administración"
en `_app_layout.html.twig` (con el texto en español ya escrito a mano
como `$default`, así que nada cambia visualmente hasta que alguien edite
esa fila desde `Label`), y un selector de idioma nuevo junto al toggle de
tema, que solo aparece si hay más de un locale disponible.

**Datos sembrados** (`seed_demo.sql`): el contenido completo de
`Account.json` (es_ES/en_US) migrado a filas de `xplaya_label`, más los
plurales de Contact/Task/Role/Label en ambos locales. Antes de esto el
formulario de Account mostraba el fallback `humanize()` puro para cada
campo (`'Credit limit'`, literal, aun con la instancia en español) — estas
filas son las que corrigen eso mismo, hoy, sin construir nada más.

## Qué falta

- Las pantallas de administración de esquema (`admin/schema/*.html.twig`)
  siguen mostrando nombres técnicos sin pasar por `label()` — no se
  tocaron en esta ronda porque son pantallas de `ROLE_ADMIN`, no las que
  ve un usuario de negocio día a día.
- No hay forma de traducir un valor de OPCIÓN dentro de un campo (por
  ejemplo, un `Enum` — que igual no existe todavía como tipo con
  catálogo real, ver docs/14 y `SchemaSynchronizer::UNSUPPORTED_FIELD_TYPES`).
- `backend/config/reference.php` es un archivo generado (ayuda de IDE);
  se lo actualizó a mano para reflejar `available_locales` pero lo
  correcto, cuando haya oportunidad, es regenerarlo con el comando de
  Symfony correspondiente en vez de editarlo directamente.
- Los archivos `Resources/i18n/{es_ES,en_US}/Account.json` quedan como
  referencia histórica del diseño de docs/04 — no los lee nada; se pueden
  borrar cuando se quiera.
