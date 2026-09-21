# 51 · Búsqueda del CRUD genérico configurable por entidad (B030)

## Pedido de Cristian (verbatim, en vivo)

> En qué archivo está el procesamiento de la búsqueda para esta petición
> `entities/Label?limit=25&q=Onda`?
>
> Quiero poder modificarla. Al parecer no está funcionando o está muy
> estricta.

## Diagnóstico: no es estricta, no busca nada

`DataAccess::buildSearchColumns()` armaba las columnas donde comparar el
término a partir de una lista fija, igual para **cualquier** entidad:

```php
private const DEFAULT_SEARCH_FIELDS = ['name', 'description', 'firstName', 'lastName'];
```

`Label` (`LabelDefinition.php`) tiene los campos `labelKey`/`locale`/
`label` - ninguno de los cuatro de la lista. El cruce contra los campos
reales de la entidad daba `[]`, y tanto `fetchRows()` como `countRows()`
tratan una lista de columnas vacía como "sin término de búsqueda" (está
documentado así en el propio método) - así que `q=Onda` se descartaba en
silencio y devolvía las primeras `limit` filas sin filtrar. No hay
ninguna excepción ni mensaje: se ve exactamente como "no encuentra nada" o
"ignora el término", nunca como un error.

El propio comentario que tenía la constante ya anticipaba esto: "fijos
por ahora ... el lenguaje de filtros genérico, configurable por entidad,
queda reservado para más adelante". Este trabajo es ese "más adelante".

No es un problema aislado de `Label`: cualquier entidad de código con
campos fuera de esa lista (una `*Definition` nueva, mañana) iba a pisar
la misma piedra en silencio. `Role` no la sufre porque sí tiene
`name`/`description`.

## Decisión (presentada a Cristian, dos caminos)

1. **Parche puntual**: sumar `'labelKey'`/`'label'` a la lista fija.
   Resuelve `Label` hoy, pero acopla el motor genérico a los nombres de
   campo de una entidad puntual - la próxima entidad de código con
   campos distintos vuelve a pisarla.
2. **Declarativo por entidad** (elegido): cada `EntityDefinition` declara
   sus propios campos buscables, con un default igual al fijo de antes
   para no tocar ninguna entidad existente.

## Qué se hizo

`EntityDefinition` gana un método nuevo, con implementación por
defecto (no abstracto - la mayoría de las entidades no necesita
sobrescribirlo):

```php
public function searchFields(): array
{
    return EntityMeta::DEFAULT_SEARCH_FIELDS; // ['name', 'description', 'firstName', 'lastName']
}
```

`LabelDefinition` lo sobrescribe:

```php
public function searchFields(): array
{
    return ['labelKey', 'label'];
}
```

`EntityMeta` (el único objeto que el motor conoce - ver su docblock) gana
la propiedad `readonly array $searchFields`, poblada por
`EntityDefinition::toMeta()` y con default `null -> self::
DEFAULT_SEARCH_FIELDS` en el propio constructor - mismo patrón que ya
usaba `$detailLayout` (`?DetailLayout $detailLayout = null` con fallback
en el cuerpo del constructor). La constante `DEFAULT_SEARCH_FIELDS` se
movió de `DataAccess` a `EntityMeta`: es metadata de la entidad, no una
política del motor de acceso, y ahora la necesitan dos consumidores
(`EntityDefinition` y `EntityMeta` mismo).

`DataAccess::buildSearchColumns()` itera `$meta->searchFields` en vez de
la constante fija - una línea de cambio, el resto del método (descartar
en silencio lo que la entidad no tenga o el actor no pueda leer) sigue
igual.

### El detalle que casi se pierde: `CompositeEntityMetaProvider`

`Label` es una entidad de código, y el pipeline de `all()` reconstruye su
`EntityMeta` en cada paso que le aplica algo administrable (una
customización vía Entity Manager, una fórmula calculada, una relación
`ManyToMany`, un layout de detalle guardado) - cuatro métodos privados
(`withExtraFields`/`withRelations`/`withFormulas`/`withDetailLayout`),
cada uno reconstruyendo un `EntityMeta` nuevo a partir del anterior con
argumentos posicionales. Si `searchFields` no se reenviara explícitamente
en los cuatro, cualquiera de esos pasos aplicado alguna vez sobre `Label`
(hipotético hoy, pero el mecanismo es genérico y no lo prohíbe) pisaría
`labelKey`/`label` de vuelta al default fijo - reintroduciendo el mismo
bug de forma más sutil, solo visible después de tocar alguna de esas
pantallas. Los cuatro métodos ahora reenvían `searchFields:
$meta->searchFields` explícitamente.

## Qué NO se tocó (fuera de alcance, para que quede anotado)

Una entidad de negocio creada desde el Entity Manager
(`SchemaSynchronizer::createEntity()`) siempre provisiona `name`/`detail`
(no `description`) como campos de negocio comunes. Con la lista fija
actual, el cuadro de búsqueda de esas entidades solo compara contra
`name` - `detail` nunca entra, porque no está en
`EntityMeta::DEFAULT_SEARCH_FIELDS`. No es el bug que reportaste (no es
"no busca nada", busca solo por nombre) y no lo toqué en esta ronda - lo
dejo anotado porque el mismo mecanismo que arregla `Label` serviría para
esto: agregar `'detail'` al default, o - más preciso - dejar que
`DbEntityMetaProvider` declare `searchFields: ['name', 'detail']` para
las entidades que administra.

## Tests nuevos

`backend/tests/Integration/DataAccessTest.php`:
- `test_list_searches_an_entitys_own_declared_fields_not_just_the_generic_defaults`:
  dos filas en `xplaya_label`, busca "Onda", encuentra solo la que
  corresponde por `label`.
- `test_list_search_on_label_also_matches_the_label_key`: busca por
  `labelKey` exacto, mismo mecanismo.

## Qué falta para probarlo

- `phpunit`/`deptrac` reales (no corren en este entorno).
- Confirmar en el navegador: `/entities/Label?q=Onda` (o cualquier
  término presente en el texto o en la clave de una etiqueta) devuelve
  solo las filas que corresponden, no todas.
- Si alguna vez se agrega una relación/fórmula/layout administrado sobre
  `Label` desde las pantallas genéricas, confirmar que la búsqueda sigue
  funcionando después (es justo lo que los cuatro `with*()` de
  `CompositeEntityMetaProvider` ahora garantizan).
