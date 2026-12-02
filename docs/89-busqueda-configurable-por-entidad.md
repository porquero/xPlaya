# 89 — Búsqueda configurable por entidad

## Pedido
Poder incluir en el cuadro de búsqueda del listado los campos creados por el
administrador. Hasta ahora solo se buscaba en `name`, `description`,
`firstName` y `lastName` (`EntityMeta::DEFAULT_SEARCH_FIELDS`).

## Decisión
Se eligió configurar por entidad (frente a buscar en todos los campos de texto
o a ofrecer un interruptor por campo). Nueva pantalla "Búsqueda" en el menú
Layout de cada entidad: una lista de casillas con los campos buscables.

## Diseño
- Tabla `xplaya_entity_search_layout` (`entity_name`, `fields` JSON), migración
  `database/migraciones/89-busqueda-configurable-por-entidad.sql`.
- `SearchLayoutGatewayInterface` / `PdoSearchLayoutGateway` (en la allowlist de
  `ConnectionIsolationPass`).
- `CompositeEntityMetaProvider::withSearchFields()` reemplaza
  `EntityMeta::$searchFields`; una entidad sin fila conserva los que traía.
- `SchemaSynchronizer::setSearchFields()` valida campos conocidos, no internos
  ni deprecados y sin repetir; lista vacía vuelve al valor por defecto; invalida
  el catálogo.
- `DataAccess::buildSearchColumns()` no cambia: ya respeta la lectura por campo.
- Pantalla: `SchemaEntityLayoutSearchPageController`, ruta
  `/admin/schema/entities/{entity}/layout/search`.
