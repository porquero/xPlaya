# 38 — Layouts administrables de detalle/formulario (diseño)

Pedido de Cristian: "el manejo de layouts de las vistas de detalles de
entidades. El foco es que por UI se pueda diseñar el formulario y que la
vista de detalle del registro de una entidad respete lo que el usuario
organizó en el grid" — arrastrando campos para organizarlos en filas y
columnas, considerando separadores, grupos de campos con título y tabs.
Aclaró aparte, como trabajo de una etapa posterior y explícitamente fuera
de esta ronda: que el widget de cada campo pueda variar según su tipo de
dato (deslizador, selector de fecha, etc.).

Esta ronda es de diseño únicamente — no se tocó código. El objetivo es
dejar registrada la decisión para que la implementación (cuando se
arranque) no tenga que resolver otra vez las preguntas de fondo.

## 0. Alcance de esta ronda (cuatro decisiones de Cristian)

Antes de proponer nada se investigó el estado real del layout en el motor
(`Access/Meta/Layout.php`, `EntityFormFields.php`, `entity/detail.html.twig`)
y se le presentaron a Cristian cuatro decisiones, las cuatro resueltas con la
opción recomendada:

1. **Quién diseña el layout**: un administrador configura un layout único
   por entidad, y todos los roles lo ven igual — la seguridad de campo
   (`FieldSecurity`) sigue decidiendo qué se oculta dentro de ese layout.
   Se descartó, para esta ronda, que cada usuario pueda personalizar su
   propia vista (y la combinación de ambas cosas) — mucho más caro de
   construir y sin necesidad concreta planteada todavía.
2. **Profundidad de esta primera versión**: filas y columnas nada más.
   Separadores sí entran, pero como una fila especial de ancho completo,
   no como un contenedor. Grupos de campos con título y tabs quedan para
   una segunda vuelta, una vez validada la mecánica de arrastrar — ver §6.
3. **Detalle vs. formulario**: un layout compartido. El mismo árbol de
   filas/columnas se muestra de solo lectura en la vista de detalle y
   editable en el formulario de alta/edición — no dos layouts
   independientes.
4. **Ancho de celda dentro de una fila**: grid de 12 unidades, como las
   clases `col-*` de Bootstrap/Tabler — cada celda declara cuántas de esas 12
   unidades ocupa, no celdas de ancho fijo. Así un checkbox puede pedir 2-3
   unidades y compartir fila con un campo de texto que pide 6, sin que ambos
   queden forzados al mismo ancho. Se descartó, para esta ronda, simplemente
   subir el tope de celdas iguales por fila (a 6 u 8): alivia el desperdicio
   de un campo chico solo en su fila, pero no resuelve el problema de fondo,
   que es mezclar anchos distintos dentro de la misma fila — ver §2.

## 1. Por qué esto no es "extender" Layout — es construirlo

Hoy `Access\Meta\Layout` es exactamente dos listas planas de nombres de
campo:

```php
final class Layout
{
    public function __construct(
        public readonly array $listFields,
        public readonly array $detailFields,
    ) {}
}
```

Sin fila, columna, grupo ni tab — un único orden fijo que
`entity/detail.html.twig` pinta como una lista de `.datagrid-item` y que
`Http\EntityFormFields::build()` recorre en el mismo orden para armar el
formulario. Para una entidad creada por el usuario
(`DbEntityMetaProvider::toMeta()`), ese orden ni siquiera es una decisión
tomada por nadie: es el orden en que los campos se fueron agregando. No
existe hoy ninguna pantalla, ni siquiera simple, para reordenar esto.

Dos cosas de cómo está construido el motor hacen que esta ronda sea
manejable a pesar de ser una pieza nueva:

- **El layout nunca fue una decisión de seguridad.** El propio docblock de
  `Layout` ya lo dice: el orden de aparición de un campo no otorga acceso
  — un campo sin permiso simplemente no se pinta en su lugar, sea cual sea
  ese lugar. Esto significa que todo lo que sigue puede vivir del lado de
  presentación (`Access/`, `Schema/`, `Http/`) sin tocar `ScopeResolver`,
  `FieldSecurity` ni `DataAccess` en absoluto.
- **Detalle y formulario ya comparten la misma lista** (`meta.layout.
  detailFields`), que es exactamente lo que la decisión 3 pedía mantener
  — no hay que unificar nada que hoy esté separado.

## 2. Modelo de datos propuesto

Una tabla nueva, **independiente de `xplaya_entity_definition`** — mismo
criterio que ya se usó para `xplaya_entity_formula`, que el propio
comentario en `schema.sql` marca como "independiente de
`entity_definition` a propósito" para alcanzar por igual a una entidad de
código (Account, Contact, Task) y a una creada por el usuario, sin forzar
a la primera a tener una fila en una tabla que hoy es solo de Fase 2:

```sql
CREATE TABLE xplaya_entity_layout (
    entity_name  VARCHAR(100) NOT NULL,
    layout       JSON         NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

El contenido de `layout` es un árbol chico, acorde a que esta versión es
solo filas/columnas: un array de filas, cada fila un array de celdas, cada
celda un campo o un separador — y, por la decisión 4 de §0, cada celda lleva
además un `width` en doceavos, el mismo criterio que las clases `col-*` de
Bootstrap/Tabler:

```json
[
  { "cells": [ { "type": "field", "name": "name", "width": 12 } ] },
  { "cells": [
      { "type": "field", "name": "industry", "width": 6 },
      { "type": "field", "name": "website", "width": 6 }
  ] },
  { "cells": [ { "type": "separator", "width": 12 } ] },
  { "cells": [
      { "type": "field", "name": "isActive", "width": 3 },
      { "type": "field", "name": "isVip", "width": 3 },
      { "type": "field", "name": "creditLimit", "width": 6 }
  ] }
]
```

Una fila no tiene un número fijo de celdas ni de columnas — tiene celdas
cuyos anchos suman hasta 12. El editor (§5) es quien impide guardar una fila
que se pase de 12; el motor, del lado de lectura, no necesita validarlo de
nuevo porque nunca lee nada que el propio editor no haya escrito.

Se lee y se escribe siempre entero — igual que ya hace `entity_formula`
con su texto plano — nunca por fila individual. **Nada de esto reemplaza a
`Layout::$detailFields`**: cuando una entidad todavía no tiene fila en
`xplaya_entity_layout`, se sigue viendo exactamente como hoy (una columna,
un campo por fila, `width: 12` cada uno, en el orden actual) — el fallback
lo arma quien construya el árbol (§3), nunca Twig. Esto es lo que permite
que ninguna entidad existente se rompa el día que esto se despliegue, y que
migrar sea opcional, entidad por entidad, no un cambio de una sola vez.

## 3. Dónde vive en el motor

- **`Access\Contract\LayoutGatewayInterface`** — puerto de solo
  lectura/escritura sobre `xplaya_entity_layout`, mismo patrón que
  `LabelGatewayInterface`.
- **`Infrastructure\Persistence\PdoLayoutGateway`** — PDO liso, mismo
  molde que `PdoLabelGateway`/`PdoMenuGateway`.
- **Un value object nuevo en `Access\Meta`** (a nombrar en la
  implementación — candidato: `DetailLayout`, con `Row`/`Cell` propios, y
  `Cell` cargando su `width` en doceavos junto con el tipo y el nombre de
  campo) que representa el árbol ya resuelto, con el fallback trivial
  aplicado cuando no hay fila guardada. Vive en `Access/` por el mismo
  motivo que `LabelResolver`/`ScopeResolver`: solo compone otra interfaz de
  `Access\Contract`, y deptrac ya establece ese criterio para todo lo que
  cumple esa forma.
- `EntityMeta` sumaría este árbol como una propiedad más (igual que ya
  carga `layout: Layout`), poblada por `CompositeEntityMetaProvider` con
  el mismo patrón que ya usa para fórmulas y relaciones: un `withX()`
  privado que envuelve el `EntityMeta` que venga de cualquiera de los dos
  orígenes (código o base).

## 4. Render

`entity/detail.html.twig` y `entity/_form_fields.html.twig` dejan de
recorrer `meta.layout.detailFields` a secas y pasan a recorrer el árbol de
filas: por cada fila, por cada celda, un campo (con su widget de siempre,
solo lectura o editable según corresponda) o un separador (`<hr>` o
equivalente Tabler, ocupando toda la fila). Ningún otro consumidor de
`Layout` existe hoy fuera de esos dos archivos, así que el cambio queda
contenido ahí.

## 5. El editor administrable

Pantalla nueva de `ROLE_ADMIN`, en el mismo lugar que el resto de
`/admin/schema/*` — algo como `/admin/schema/{entity}/layout`, con su link
en `entity_detail.html.twig` junto a "Fórmulas"/"Nueva relación".

La mecánica de arrastrar se resuelve con **GridStack.js** desde el arranque,
no como prueba posterior. SortableJS (ya instalado vía AssetMapper, ya usado
para el menú administrable) alcanza para reordenar una lista, pero no para
que el usuario *redimensione* una celda — y la decisión 4 de §0 hace que
redimensionar sea parte central de la mecánica, no un extra: un checkbox y
un campo de texto conviven en la misma fila justamente porque cada uno pide
un ancho distinto, y ese ancho lo define el usuario arrastrando el borde de
la celda, no una lista de valores fijos. GridStack.js está pensado
exactamente para esto (grilla de 12 columnas, celdas que se arrastran y se
redimensionan con snap a la grilla) y se instala igual que Tabler/SortableJS
— `importmap:require`, sin build step, auto-hospedado.

## 6. Lo que queda fuera de esta ronda, a propósito

- **Grupos de campos con título y tabs.** El árbol de filas/celdas ya
  queda preparado para envolverse después en esos dos contenedores sin
  reescribir lo anterior: un grupo sería un nodo con título + su propio
  array de filas adentro; una tab, una lista de grupos. Ninguna decisión
  de esta ronda (tabla propia, JSON, fallback trivial) cambia cuando eso
  se agregue.
- **Widget según tipo de dato** (deslizador, selector de fecha, etc.),
  explícitamente marcado por Cristian como etapa posterior. Encaja en el
  mismo lugar del árbol: el widget de un campo es un dato de presentación
  del nodo `{ "type": "field", "name": ... }`, nunca de `FieldDefinition`
  (que es sobre el dato, no sobre cómo se pinta) — dejar el gancho en el
  nodo de campo desde ahora evita tener que tocar el árbol otra vez
  cuando llegue esa etapa.
- **Personalización por usuario** y **layouts separados para ver y
  editar** — descartados en las decisiones 1 y 3 de esta ronda (§0), no
  por falta de valor sino porque ninguno tiene todavía una necesidad
  concreta planteada.

## 7. Qué sigue

Nada implementado todavía — esta ronda es la decisión, no la
construcción. Cuando se arranque, el trabajo tocaría: `database/schema.sql`
(tabla nueva), `Access/Contract` + `Access/Meta` (interfaz y value object
nuevos), `Infrastructure/Persistence` (gateway), `Schema/
CompositeEntityMetaProvider` (coser el árbol a `EntityMeta`),
`Http/Controller` (página del editor + endpoint de guardado, mismo
espíritu que `MenuAdminReorderController`), y
`Resources/views/entity/{detail,_form_fields}.html.twig` +
`admin/schema/entity_detail.html.twig` (link nuevo) del lado de plantillas.
