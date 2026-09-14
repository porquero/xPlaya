# Estado del proyecto — checklist ejecutivo

Vista rápida de qué está hecho y qué falta, para decidir con qué seguir.
El detalle técnico de cada fila vive en `CLAUDE.md` § Estado actual y en
`docs/NN-*.md`; este archivo no lo repite, solo lo resume en tabla. Se
actualiza en cada sesión — si algo de acá no coincide con `CLAUDE.md`,
`CLAUDE.md` manda.

## Último trabajo (esta sesión)

| Ítem | Estado |
|---|---|
| B007: catálogo de valores para campos `Enum` administrados — columna `VARCHAR(100)` + tabla nueva `xplaya_field_enum_value`, nunca `ENUM(...)` nativo, con pantalla "Valores" de administración y `<select>` real en alta/edición/detalle (docs/43) | 🟡 Aplicado, **sin commitear** — hay que aplicar el `CREATE TABLE xplaya_field_enum_value` en la base (no hay migraciones todavía); alcanza solo a un `Enum` creado desde el Entity Manager, `Task.status`/`User.userType` (código) sin tocar; **fix en vivo**: los tres controladores nuevos (`SchemaFieldEnumValues*Controller`) habían quedado sin registrar en `services.yaml` (este proyecto no usa `resource:` de autocarga, cada controlador se declara a mano uno por uno) — Symfony tiraba "Controller ... does not exist in the container" al abrir "Valores"; agregados, ya corregido; falta `phpunit`/`deptrac` reales y que confirmes en el navegador: crear un campo Lista, cargar/renombrar/borrar valores, y ver el `<select>`/la etiqueta en alta, edición y detalle |
| Formato de campo (Teléfono/Correo/Web, sin catálogo de Listas todavía — sigue B007), selector único de "Tipo" (ya no un segundo select de "Formato esperado"), y autocompletado de nombre lógico/columna al crear un campo (docs/42) | 🟡 Aplicado, **sin commitear** — columna nueva `format` en `xplaya_field_definition` (hay que aplicar el `ALTER TABLE` en la base), sin tabla nueva; `SchemaAddFieldPageController::UI_TYPES` funde `FieldType`+`FieldFormat` en un solo mapa para el `<select name="type">`, agregado a pedido de Cristian tras la primera prueba; falta `phpunit`/`deptrac` reales y que confirmes en el navegador |
| 3 bugs de invalidación de caché de metadata (docs/10) | ✅ Hecho — commit `5c28482` |
| Cuadro de búsqueda en vistas de lista (docs/12 §6) | ✅ Hecho — commit `5c28482` |
| Toolbar de página en 3 filas: sesión / búsqueda / acciones (docs/29) | ✅ Hecho — commit `f72aba4` |
| Fix: botón "Buscar" se caía a otra línea (`.input-group`) | ✅ Hecho — commit `f72aba4` |
| B006: editar/borrar entidad, campo o relación ya creados (docs/30) | 🟡 Aplicado, **sin commitear** — falta `phpunit`/`deptrac` reales y que confirmes en el navegador |
| Botón "Ver registros" en admin/schema (listado y detalle de entidad) | 🟡 Aplicado, **sin commitear** — solo Twig, no requiere phpunit/deptrac |
| B008: UI para cambio de tipo de campo (docs/31) | 🟡 Aplicado, **sin commitear** — falta `phpunit`/`deptrac` reales y que confirmes en el navegador |
| B002: pantalla de administración de permisos (docs/32) | 🟡 Aplicado, **sin commitear** — falta `phpunit`/`deptrac` reales y que confirmes en el navegador |
| Fix reportado en vivo: campos de solo lectura y diff de cambios reales en formularios (docs/33) | 🟡 Aplicado, **sin commitear** — falta `phpunit`/`deptrac` reales y que repitas en el navegador el caso de `Account.industry` |
| B010: crear/borrar grupos de menú, mover items entre grupos, editar ícono/etiqueta/`requires_admin` (docs/34) | 🟡 Aplicado, **sin commitear** — falta `phpunit`/`deptrac` reales y que confirmes en el navegador |
| Link personalizado en el menú, URL interna o externa (docs/35) | 🟡 Aplicado, **sin commitear** — falta `phpunit`/`deptrac` reales (incluye el cambio de `schema.sql`) y que confirmes en el navegador |
| Limpieza: sin referencias a `docs/NN` en 197 archivos de código; regla 14 nueva y permanente (docs/36) | 🟡 Aplicado, **sin commitear** — solo texto de comentarios/mensajes, sin cambios de lógica; igual conviene correr `phpunit`/`deptrac` una vez para confirmar |
| B009: etiquetas administrables en las pantallas de administración de esquema (docs/37) | 🟡 Aplicado, **sin commitear** — solo Twig/JS, no requiere phpunit/deptrac; falta que confirmes en el navegador |
| B019: layouts administrables de detalle/formulario — grid de 12 unidades, editor con GridStack.js (docs/38 diseño, docs/39 implementación) | 🟡 Aplicado, **sin commitear** — dos causas distintas detrás del "no puedo arrastrar", las dos resueltas: (1) `sortablejs`/`gridstack` estaban instalados solo en WSL, y al traer `assets/vendor/{gridstack,sortablejs}` a Windows quedó afuera el `importmap.php` actualizado — se agregaron a mano las tres entradas que faltaban (`sortablejs@1.15.7`, `gridstack@13.2.0`, `gridstack/dist/gridstack.min.css`); (2) con el paquete ya resuelto, `acceptWidgets: true` en `app.js` seguía rechazando el drop en silencio porque ese valor le exige al elemento arrastrado matchear `.grid-stack-item` (la clase que GridStack agrega recién a las celdas YA puestas en una grilla, no a las filas de "Campos disponibles") — cambiado a `acceptWidgets: '.layout-available-field'`, el mismo selector que ya usa `GridStack.setupDragIn()`, ver docs/39 punto 5. Ojo aparte: `assets/vendor/installed.php` (bookkeeping de `importmap:require`/`update`, no se usa en runtime) sigue siendo el de antes de WSL — no bloquea nada, pero conviene traerlo si en algún momento corrés `importmap:update`/`outdated` sobre estos paquetes. Falta aplicar el `CREATE TABLE xplaya_entity_layout` en la base, `phpunit`/`deptrac` reales, tests nuevos, y volver a probar el editor en el navegador |
| Franja fija de auditoría en el detalle: usuario asignado, creado/modificado por y cuándo, equipos vía `entity_team`, todo en una línea y con "Usuario asignado"/"Equipos" editables con permiso (docs/40) | 🟡 Aplicado, **sin commitear** — sin tabla ni columna nueva, dos endpoints POST nuevos (`EntityAssignController`, `EntityTeamsController`) que solo llaman al `DataAccess::update()` de siempre; falta `phpunit`/`deptrac` reales y que confirmes en el navegador (incluida la reasignación/cambio de equipos en vivo) |
| B001 (parcial): contraseña y equipos de usuario desde `/entities/User/new` y `/edit`, admin-only (docs/41) | 🟡 Aplicado, **sin commitear** — método nuevo `HumanUserGatewayInterface::replaceUserTeams()` (tabla `xplaya_user_team`, ya existía), sin tabla ni columna nueva; "es administrador" queda fuera a propósito, sigue por consola; falta `phpunit`/`deptrac` reales y que pruebes en el navegador: crear usuario con contraseña y equipos, editar solo equipos sin tocar contraseña, confirmar que un usuario `service` no puede recibir contraseña por acá |

## Hecho (commiteado y verificado), más reciente primero

| Doc | Qué es | Estado |
|---|---|---|
| docs/29 | Toolbar de página en 3 filas (sesión / búsqueda / acciones) + fix `.input-group` | ✅ Verificado por vos en el navegador |
| docs/28 | Menú de navegación administrable (mostrar/ocultar, reordenar arrastrando) | ✅ Verificado por vos en la app |
| docs/27 | Etiquetas administrables desde el navegador + idioma real | ✅ phpunit + deptrac |
| docs/26 | Picker: confirmar/cancelar (single) + "Solo disponibles" (multi) | ✅ Verificado por vos en vivo |
| docs/25 | Picker de relacionados excluye lo ya relacionado | ✅ Hecho |
| docs/24 | Diagrama visual (A > relación < B) en "Nueva relación" | ✅ Hecho, corrigió un bug real de labels invertidos |
| docs/23 | Campos por defecto (`name`, `detail`) al crear entidad | ✅ Hecho, corrigió listado vacío |
| docs/22 | Permisos por defecto al crear entidad (`grantsFullEntityAccess`) | ✅ Hecho, corrigió entidad "pqr" sin acceso |
| docs/21 | Picker + panel de registros relacionados (BelongsTo / HasMany) | ✅ Hecho |
| docs/20 | Relaciones administradas 1:N / N:1 | ✅ Hecho |
| docs/19 | Campos calculados (`ExpressionLanguage`, no PHP libre) | ✅ Hecho |
| docs/18 | `isCustomizable` — agregar campos a entidades de código | ✅ Hecho |
| docs/17 | Entity Manager real (crear entidad/campo por HTTP) | ✅ Hecho |
| docs/16 | Toggle de tema claro/oscuro | ✅ Hecho |
| docs/15 | Plantilla visual Tabler | ✅ Hecho |
| docs/14 | CRUD humano genérico (Account, Contact, Task) | ✅ Hecho |
| docs/13 | UI Twig + autenticación humana (login/logout) | ✅ Hecho |
| docs/12 | Autenticación de servicio + API HTTP genérica | ✅ Hecho |
| docs/10 §8 | Cambio de tipo de campo (*expand and contract*, Messenger/Lock/Workflow) | ✅ Hecho — Messenger/Lock/Workflow no se pudieron instalar en el sandbox original, ver docs/06 |
| docs/10 §7 | `SchemaSynchronizer`: crear entidad + agregar campo (camino instantáneo) | ✅ Hecho |
| docs/08 §2, 09 | Ver/anonimizar datos personales (Ley 21.719) | ✅ Hecho — falta exponerlo operativamente (ver Pendiente) |
| docs/00–07 | Esquema de base de datos, capa de acceso, motor de permisos, migración a Symfony | ✅ Hecho y verificado contra MariaDB real |

## Pendiente (backlog, agrupado por área)

Para continuar con un ítem puntual, decime "Continúa con BXXX" usando el ID
de la primera columna.

| ID | Área | Qué falta | Referencia |
|---|---|---|---|
| B003 | Permisos | Ocultar en el CRUD las acciones que el rol no tiene permitidas (hoy se entera recién al enviar) | docs/14 §6 |
| B004 | Relaciones | Escritor de junction genérico para `ManyToMany` | docs/21 §5 |
| B005 | Relaciones | `Uno a Uno` y self-relations | docs/20 §5 |
| B011 | SchemaSynchronizer | Concurrencia entre instancias distintas (el lock actual es de una instancia contra sí misma) | docs/10 §6, §8 |
| B012 | SchemaSynchronizer | Rollback más allá de que `failed` sea terminal | docs/10 §8 |
| B013 | SchemaSynchronizer | Destino `NOT NULL` en cambio de tipo de campo | docs/10 §8 |
| B014 | SchemaSynchronizer | Conversión texto libre ↔ `Int`/`Decimal`/`DateTime` | docs/10 §8 |
| B015 | Permisos globales | 6 sin implementar: `user`, `export`, `massUpdate`, `groupEmailAccount`, `followerManagement`, `message` | docs/09 |
| B016 | Datos personales | Exponer `DataPrivacy` operativamente (consola o API — hoy solo PHP directo) | docs/08 §2 |
| B017 | Deuda técnica | `ApiTokenCodecTest`: `@dataProvider` por docblock (deprecado en PHPUnit 11) → atributo `#[DataProvider]` | 1 línea, ofrecido y sin confirmar |
| B018 | Infra | Checklist de subida de LTS de Symfony, cuando toque (política de todas las instancias juntas) | docs/06 |
| B020 | Deuda técnica | Menú: un link personalizado no deja el grupo desplegado al navegar a su URL, a diferencia de otros ítems (ej.: el grupo se despliega solo en `/entities/Label`, no en `/admin/permissions` agregado como link personalizado) | docs/35 |
| B021 | Deuda técnica | En `/admin/schema/entities/{entity}/fields/{campo}/change-type`, el `div.alert-info` que explica el expand-and-contract cita "(regla 11)" en texto de cara al usuario — información interna del proyecto filtrada a la UI, mismo espíritu que la regla 14 (nunca citar referencias internas fuera de `docs/*.md`/`CLAUDE.md`/`ESTADO.md`), aunque regla 14 en sí habla de `docs/NN`, no de "reglas" numeradas | docs/31, `Resources/views/admin/schema/field_type_change.html.twig` |
| B022 | Deuda técnica | En `/admin/schema/entities/{Entidad}`, cambiar el texto del botón "Ver registros" por "Ver {Entidad en plural}" | `Resources/views/admin/schema/{list,entity_detail}.html.twig` |
| B023 | Deuda técnica | En `/entities/User/{id}/edit`, el campo "Equipos" no muestra el listado al hacer click (recién filtra cuando se escribe) — el buscador compartido (`relation-picker-search`) solo dispara `runSearch()` en el evento `input`, sin uno en foco/click que liste sin filtro todavía; afecta a todo picker que use el mismo componente, no solo Equipos | docs/41, `backend/assets/app.js` (`runSearch`) |
| B024 | Entity Manager | Reordenar los valores del catálogo de un campo `Enum` (hoy solo se agregan al final, sin drag-and-drop ni subir/bajar) | docs/43 |
| B025 | SchemaSynchronizer | `Enum` como origen o destino de `changeFieldType()` (expand-and-contract) — hoy `SUPPORTED_TYPE_TRANSITIONS` sigue sin ninguna transición para `Enum` | docs/43, docs/10 §8 |
| B026 | Entity Manager | Comando de consola para cargar/renombrar/borrar valores del catálogo de un campo `Enum` (hoy solo desde `/admin/schema/.../enum-values` en el navegador) | docs/43 |
| B027 | Etiquetas e idioma | Conectar las etiquetas del catálogo de `Enum` al sistema de `xplaya_label` (i18n) — docs/37 lo había marcado bloqueado justamente por la falta de este catálogo; ya no hay bloqueo técnico, pero no se hizo | docs/37, docs/43 |

## Cómo usar esto

- ¿Por dónde seguir? Mirá "Pendiente" y elegí una fila por su ID
  (B003-B005, B011-B018, B020-B027) — cada una es independiente, ninguna bloquea a otra salvo
  que se indique lo contrario. Para arrancar, decime "Continúa con BXXX".
- ¿Algo se ve raro o incompleto? El detalle completo (decisiones,
  contrapuntos, qué se evaluó y se descartó) está en el `docs/NN-*.md` de
  la columna Referencia — este archivo es solo el resumen ejecutivo.
- ¿Encontraste al probar en vivo un ajuste o fix chico que no amerita
  parar a resolverlo ya? Decime "Deuda técnica: *descripción*" y lo agrego
  a "Pendiente" con Área "Deuda técnica" y el próximo ID libre (mismo
  criterio que B017) — queda anotado sin tocar código hasta que pidas
  explícitamente "Continúa con BXXX" sobre esa fila.
- Este archivo lo mantiene al día quien te asista en cada sesión; si una
  fila queda vieja, avisá para corregirla.
