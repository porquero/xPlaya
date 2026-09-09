---
title: UI para cambio de tipo de campo (B008)
fecha: 2026-09-08
estado: implementado, sin commitear
---

# 0. Qué pide B008

`ESTADO.md`: "UI para cambio de tipo de campo (hoy solo por consola) — docs/10 §8". Antes de esto,
`SchemaSynchronizer::changeFieldType()`/`jobStatus()`/`contractFieldTypeChange()` (docs/10 §8) solo se
podían operar con los tres comandos de consola (`xplaya:schema:change-field-type`, `job-status`,
`contract-field-type`). El motor no cambia nada acá — es exactamente el mismo *expand and contract*,
la misma matriz de conversiones soportadas, el mismo lock, la misma cola síncrona de Messenger y el
mismo `contract` manual. Lo único nuevo son tres pantallas web sobre esos tres métodos, siguiendo el
mismo patrón que docs/30 ya estableció para editar/borrar campo.

# 1. `SchemaSynchronizer::allowedTypeTransitions()`

Único método nuevo de negocio. `SUPPORTED_TYPE_TRANSITIONS` (docs/10 §8) era una constante privada —
el formulario web necesita saber, para el tipo actual de un campo, qué tipos de destino ofrecer en el
`<select>` sin adivinar ni duplicar la matriz. Es una lectura pura, sin efectos:

```php
public function allowedTypeTransitions(FieldType $from): array
{
    return self::SUPPORTED_TYPE_TRANSITIONS[$from->name] ?? [];
}
```

Vacío para `String`, `Text`, `Id` o `Enum` — ninguno tiene una conversión soportada todavía (docs/10
§8: nada convierte hacia `Int`/`Decimal`/`DateTime` desde texto libre, y `Id`/`Enum` ni siquiera son
tipos de campo administrable, docs/10 §7). El formulario trata esto igual que trata un campo ya
`deprecated`: se muestra la página, sin formulario.

# 2. Las tres pantallas

**`GET/POST /admin/schema/entities/{entity}/fields/{field}/change-type`**
(`SchemaFieldTypeChangePageController`, ruta `xplaya_admin_schema_field_type_change`) — el equivalente
de `xplaya:schema:change-field-type`. Muestra el campo actual de solo lectura (nombre lógico, columna,
tipo — regla 11, inmutables para siempre) y pide **solo el tipo** del campo nuevo — pedido explícito de
Cristian: el administrador no elige nombre lógico ni columna, `deriveNewFieldNaming()` los sintetiza
sufijando el nombre del `FieldType` nuevo (`amount` + `Decimal` → `amountDecimal`/`amount_decimal`,
mismo patrón que ya usaban los ejemplos de docs/10 §8). Un choque de nombre — poco probable, posible si
ya existe un intento sin contraer sobre el mismo campo — lo rechaza `changeFieldType()` igual que
cualquier otro `\LogicException`, y se muestra como error del formulario, no se evita de antemano. El
`<select>` de tipo solo ofrece lo que `allowedTypeTransitions()` devuelve, mismo criterio que
`SchemaAddFieldPageController` ya aplica con `FieldType::Id`/`Enum`. Al iniciar el cambio, redirige a
la página del job — no al detalle de la entidad, porque lo que sigue (ver el backfill, confirmar la
contracción) pasa ahí.

**`GET /admin/schema/entities/{entity}/type-change-jobs/{job}`**
(`SchemaTypeChangeJobPageController`, ruta `xplaya_admin_schema_type_change_job`) — el equivalente de
`xplaya:schema:job-status`. Muestra estado (`pending/running/applied/failed`), filas procesadas/total,
y el mensaje de error si `failed`. `{entity}` en la URL es solo para el breadcrumb y el link de volver
— `jobStatus()` no la necesita, igual que el comando de consola tampoco la pide.

**`POST /admin/schema/entities/{entity}/type-change-jobs/{job}/contract`**
(`SchemaContractFieldTypePageController`, ruta `xplaya_admin_schema_type_change_contract`) — el
equivalente de `xplaya:schema:contract-field-type`. Solo aparece en la página del job cuando el estado
es `applied`. Al fallar (job todavía no aplicado) vuelve a la página del job con el error en flash; al
tener éxito redirige al detalle de la entidad, donde el resultado se vuelve visible: el campo viejo
pasa a `deprecated` en la tabla de Campos.

# 3. Dónde entra en `entity_detail.html.twig`

Un link "Cambiar tipo" nuevo en la tabla de Campos, al lado de "Editar" — mismo criterio de visibilidad
que ya usa docs/30: solo si el campo está en `managedFieldNames` (tiene fila en `field_definition`,
así que `changeFieldType()` puede operar sobre él) y no está ya `deprecated`. Además, solo si
`allowedTypeTransitions()` no devuelve vacío para su tipo actual —
`SchemaEntityDetailPageController` calcula esto una vez por campo (`typeChangeableFieldNames`) para no
ofrecer un botón que el propio `SchemaSynchronizer` va a rechazar siempre.

# 4. Qué NO cambia

Nada de docs/10 §8 se toca: la matriz de conversiones sigue siendo la misma (`Int → Decimal/String/
Text`, `Decimal → String/Text`, `Bool → Int`, `DateTime → String`), el campo nuevo sigue siendo siempre
`nullable` sin default, la contracción sigue siendo manual, `failed` sigue siendo terminal, y no hay
recorte automático de referencias externas ni conversión desde/hacia tipos de texto libre. Tampoco hay
una pantalla que liste "jobs en curso de esta entidad" — si un administrador navega fuera de la página
del job antes de contraer, la única forma de volver es con el id del job (`bin/console
xplaya:schema:job-status <job>` sigue funcionando igual); es la misma limitación que ya tenía el flujo
de consola, no una regresión de esta ronda.

# 5. Verificación sugerida

- `test_allowed_type_transitions_matches_the_documented_matrix()` (nuevo, en
  `FieldTypeChangeTest.php`) — confirma que `allowedTypeTransitions()` devuelve exactamente
  `SUPPORTED_TYPE_TRANSITIONS`, incluidos los casos vacíos (`String`, `Text`, `Id`, `Enum`).
- El resto de `FieldTypeChangeTest.php` (sin cambios) sigue cubriendo el motor real —
  `changeFieldType()`/`contractFieldTypeChange()` en sí no cambiaron una línea.
- Manual en el navegador: entrar a `/admin/schema/entities/Vendor` (o cualquier entidad con un campo
  `Int`/`Decimal`/`Bool`/`DateTime` administrado), click en "Cambiar tipo", completar el formulario,
  confirmar que redirige a la página del job ya `applied` (transporte síncrono), y que "Confirmar y
  retirar campo viejo" deja al campo original como `deprecated` en la tabla de Campos.
