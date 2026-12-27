---
name: agregar-campo
description: Agrega un campo a una entidad existente de xPlaya (texto, número, fecha, lista, link, moneda…), con su columna física, etiqueta y reglas de validación. Úsala cuando un requerimiento pida registrar un dato nuevo sobre algo que ya existe.
---

# Agregar un campo a una entidad

> **Commit base de esta receta:** `5b02d9b`. Lo marcado _(inferido)_ lo deduje leyendo el código. Contexto en `docs/EXTENDING.md`; símbolos en `docs/CODEMAP.md`.

## Cuándo usarla

Cuando falta un dato sobre una entidad que ya existe. Si el dato necesita una entidad propia (con varios registros por cada uno de los de la otra), usa `crear-entidad` y una relación.

## Decisiones previas

1. **Nombre lógico** en camelCase (`taxId`). **No se puede renombrar ni cambiar su tipo por edición** (regla 11); el tipo cambia solo por el proceso de tres pasos.
2. **Columna física** en snake_case (`tax_id`). Si la columna ya existe en la tabla, el comando se rechaza antes de tocar nada.
3. **Un nombre de campo borrado no se puede reutilizar** en la misma entidad: el sistema lo rechaza con el mensaje "fue borrado". Elige otro nombre.
4. **¿Es obligatorio?** "Obligatorio" es una regla de negocio ("Requerido" + valor de respaldo opcional), distinta de `NOT NULL` en la base. Se configura en la pantalla web, no por consola.
5. **¿Dato personal?** Marca la bandera si corresponde a privacidad. **No restringe accesos** (regla 5).

## Pasos

### Por consola

```
php bin/console xplaya:schema:add-field <Entidad> <nombreLogico> <columna> <tipo> [--not-null --default=VALOR] [--personal-data] [--label="..."] [--label-plural="..."]
```

Tipos aceptados por el comando: `string`, `text`, `int`, `decimal`, `bool`, `datetime`, `date`, `time`, `enum`. Para los demás usa la web.

Reglas del motor:
- `--not-null` exige `--default`.
- Un `enum` no puede ser `NOT NULL` ni llevar `--default`; nace con el catálogo de valores vacío.
- Un `text` no admite valor por defecto.

### Por la web (necesaria para lo que la consola no cubre)

`/admin/schema/entities/{Entidad}/fields/new` (requiere `ROLE_ADMIN`). Solo desde la web:
- **Formatos:** Teléfono, Correo, Link (con plantilla `mailto:`/`tel:`/`https://`/WhatsApp), Ubicación y Autonumérico (folio).
- **Archivo**, **varios archivos**, **matriz** y **botones de acción**.
- **Sí / No como icono** y **color** por valor de una lista.
- **Patrón de validación** (regex) para texto.
- **Fecha** con precisión "fecha completa" o "mes y año".
- **Campo tipo Moneda** (crea tres campos y una fórmula).
- **Requerido** y su valor de respaldo, **texto de ayuda** y "Dato personal".

Valores de una lista (`enum`): `/admin/schema/entities/{Entidad}/fields/{campo}/enum-values`. Un valor, una vez creado, no cambia; solo su etiqueta.

### Si el campo depende de otro (opcional)

Para que el campo **se muestre**, sea **obligatorio** o quede de **solo lectura** solo cuando otro campo tenga cierto valor ("si el estado es Rechazado, aparece el motivo y es obligatorio"): botón **Dependencias** en `/admin/schema/entities/{Entidad}` (requiere `ROLE_ADMIN`), o `SchemaSynchronizer::setFieldDependencies()`. Solo se compara contra los valores posibles del campo de referencia: los valores de una lista, Sí/No, o "tiene valor / está vacío" para cualquier otro tipo. Un campo oculto no se guarda y nunca es obligatorio. Crea antes el campo y los valores de la lista que la regla nombra. Con el efecto "Solo lectura" el destino también puede ser una relación del registro (registros relacionados): mientras se cumpla la condición no se pueden agregar, seleccionar, quitar ni modificar sus registros desde ese registro.

### Si el campo lo mantiene el sistema (solo lectura)

Marca **"Solo lectura"** al crear o editar el campo (`/admin/schema/entities/{Entidad}/fields/{campo}/edit`, o `SchemaSynchronizer::setFieldReadOnly()`): las personas y las integraciones externas no lo escriben, pero las fórmulas y las reglas automáticas sí. El valor convertido de un campo Moneda es un campo de este tipo.

### Después de crear el campo

1. **Layouts.** `DbEntityMetaProvider` arma por defecto el listado y el detalle con todos los campos. Si la entidad ya tiene un layout guardado, el campo nuevo **no aparece** hasta agregarlo _(inferido)_ en `/admin/schema/entities/{Entidad}/layout/detail` y `.../layout/list`.
2. **Permisos.** Un campo sin excepción hereda el permiso de su entidad (regla 4): normalmente no hay que hacer nada. Una excepción por campo se configura con `configurar-permiso`.
3. **Cambio de tipo posterior.** `xplaya:schema:change-field-type` → `xplaya:schema:job-status` → `xplaya:schema:contract-field-type`.

## Archivos involucrados

No se edita ninguno. Para referencia: `Admin/SchemaSynchronizer.php` (`addField()`, `addCurrencyField()`, `setFieldRequired()`), `Command/AddFieldCommand.php`, `Http/Controller/SchemaAddFieldPageController.php`.

## Registro

Ninguno. Es metadata en la base; el catálogo se invalida solo.

## Ejemplo completo

Requerimiento: "el proveedor tiene un RUT, que es dato personal".

```
php bin/console xplaya:schema:add-field Vendor taxId tax_id string --personal-data --label="RUT"
```

Requerimiento: "el proveedor tiene un estado (Activo / Suspendido)".

```
php bin/console xplaya:schema:add-field Vendor status status enum --label="Estado"
```

Luego, en la web: `/admin/schema/entities/Vendor/fields/status/enum-values`, y agrega `active` → "Activo" y `suspended` → "Suspendido" (el código no cambia después; la etiqueta sí).

## Verificar

- El campo aparece en `/admin/schema/entities/{Entidad}`.
- Crear un registro desde `/entities/{Entidad}/new` lo muestra en el formulario (si el layout lo incluye).
- Una API: `PATCH /api/entities/{type}/{id}` con ese campo guarda, y con un valor inválido responde 422.

## Qué no hacer

- No hagas `ALTER TABLE` a mano.
- No renombres el campo editando la base: corrompería las etiquetas y las excepciones de permiso de campo.
- No intentes reusar el nombre de un campo borrado.
- No cambies el tipo con `ALTER`: usa el proceso de tres pasos.
