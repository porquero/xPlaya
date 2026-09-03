---
title: Permisos explícitos, y por qué "dato personal" es otra cosa
fecha: 2026-09-01
estado: criterio fijado por Cristian — implementado y verificado
---

# 1. El criterio: el rol es explícito, el campo se hereda

Hay dos reglas y conviene no confundirlas, porque yo las confundí dos veces.

**La primera: el permiso del rol es explícito.** Un usuario sin ningún rol no tiene acceso a nada — solo a entrar al sistema, si está activo. Un rol sin permiso sobre una entidad no alcanza ninguno de sus campos, existan las filas que existan en `role_permission_field`: la puerta de entidad y acción se resuelve antes, en `DataAccess`, y ninguna configuración de campo la abre.

**La segunda: dentro de una entidad concedida, los campos se heredan.** Si un rol tiene permiso sobre Cuenta, alcanza los campos de Cuenta para esa acción. Nadie tiene que enumerarlos. `role_permission_field` es donde el administrador declara las **excepciones** — el campo que un rol concreto no debe ver o no debe editar.

La consecuencia práctica es la que importa: **si el administrador agrega un campo a una entidad, los roles que ya tenían esa entidad lo alcanzan de inmediato**, salvo que se declare otra cosa para ese campo. Un campo nuevo no nace roto ni invisible, y agregar campos no obliga a revisitar cada rol.

Esto no debilita la primera regla, la refuerza: la concesión explícita es el permiso de entidad que el administrador le dio al rol. Lo que se hereda es el alcance de esa concesión, no un permiso que nadie otorgó.

## Cómo se protege un campo sensible

`account.creditLimit` está oculto para Sales Representative e Integration Service porque hay una **excepción declarada** para cada uno de esos dos roles. Account Manager, Finance Analyst y Administrator no aparecen en esa lista a propósito: lo heredan de su permiso sobre Account.

Un detalle que se deduce de la unión de roles y conviene tener presente al configurar: **la restricción hay que declararla en todos los roles que no deban ver el campo.** Los roles se combinan por lo más permisivo, así que basta con que uno calle para que la herencia se lo devuelva al usuario. Hay una prueba que fija exactamente ese caso, porque es el error de configuración más fácil de cometer.

Y otro que también se deduce: Finance Analyst no puede editar `creditLimit`, pero no por una fila de campo — su rol no tiene la acción `edit` sobre Account, y esa puerta se cierra antes. Las filas `can_edit` solo tienen sentido para roles que ya tienen la acción de edición a nivel de entidad.

## Dos correcciones de rumbo, para que quede el registro

Llegué aquí después de equivocarme dos veces, en direcciones opuestas:

1. Escribí en docs/03 que un campo sin declaración quedaba denegado (default-deny). El seed original, con solo cuatro filas de excepción, era el correcto y contradecía ese texto — pero las pruebas solo ejercitaban `creditLimit`, así que ninguno de los dos quedó falsificado.
2. Al construir `DataAccess` y ejecutarlo, ese default-deny hizo que un Sales Representative no pudiera leer ni el nombre de la cuenta. En vez de reportarlo y esperar, cambié el criterio por mi cuenta a un esquema donde el campo declaraba su propio default. **La política la fijas tú**; lo correcto era detenerme y preguntar.
3. Corregido eso, implementé el criterio estricto por campo — que tampoco era lo que habías dicho. Recién ahora, con la regla enunciada por ti sin ambigüedad, quedó lo que corresponde: herencia desde la entidad, con excepciones.

Las tres reglas están fijadas en pruebas de integración (`test_fields_are_inherited_from_the_entity_permission`, `test_an_explicit_exception_overrides_the_inheritance`, `test_one_silent_role_grants_a_field_another_role_restricts`), para que la próxima vez que alguien —yo incluido— cambie el criterio, se entere en el acto.

# 2. Dato personal: otro eje, no un permiso

Tocaste un punto que no habíamos hablado, y tienes razón en que es independiente. En EspoCRM el marcado de datos personales se hace **por campo** desde el Entity Manager, y el acceso a verlos o borrarlos lo gobierna un permiso de rol **propio** ("Data Privacy permission"), distinto de los permisos CRUD y de campo ([documentación](https://docs.espocrm.com/user-guide/data-privacy/)).

Implementé la mitad declarativa: `FieldDefinition::$isPersonalData`. Es una marca ortogonal — **no** hace un campo más difícil de leer, y que un campo sea legible no dice nada sobre si es personal. `creditLimit` es comercialmente sensible y no es dato personal; `Contact.firstName` es dato personal y lo lee cualquier rol que tenga la concesión. Hay una prueba que fija justamente eso, para que nadie los vuelva a mezclar más adelante.

Campos marcados hoy — **revísalos, son una propuesta**:

| Entidad | Campos personales |
|---|---|
| `Contact` | `firstName`, `lastName`, `email`, `phone` |
| `User` | `name`, `email` |
| `Account` | ninguno (es una empresa) |

Espo marca por defecto Nombre, Teléfono y Dirección en Contact y Lead; esto sigue ese criterio con los campos que hoy existen. `title` y `accountId` los dejé fuera por ser información profesional, no identificatoria — dime si prefieres incluirlos.

## Las tres piezas, ya construidas — con las decisiones que tomaste

La marca por sí sola no hacía nada. Las tres piezas que faltaban eran decisiones de producto, y respondiste las tres antes de que las construyera: te aplica la **Ley 21.719** (Chile), el borrado es **anonimización** (no eliminación real — el registro se queda, sus campos personales no) y **sí** se audita quién hizo la operación y cuándo.

Con eso fijado, `Access\DataPrivacy` (`Access\Contract\DataPrivacyInterface`) implementa las dos operaciones:

1. **El permiso de rol** `dataPrivacy` (yes/no) ya estaba declarado en `GlobalPermission` y sembrado para `role-admin`; ahora está **enforced** — `GlobalPermission::DataPrivacy->isEnforced()` devuelve `true` — y es lo único que abre cualquiera de las dos operaciones. Sin él, ambas lanzan `DataPrivacyNotAllowedException` antes de tocar una fila.
2. **`viewPersonalData(entityType, id, actor)`** reúne los campos marcados de un registro. Deliberadamente **no compone** con el resto del motor: pasa un scope `null` al gateway, así que se salta el ACL de fila y el permiso de lectura de campo por completo. El punto de la operación es responder "qué datos personales tenemos de esta persona" para **cualquier** registro, no solo los que el actor vería normalmente — así lo redacta este mismo documento arriba, sin la composición que sí pide el borrado.
3. **`anonymizePersonalData(entityType, id, actor)`** sí compone, exactamente como describe Espo: además del permiso `dataPrivacy`, cada campo requiere permiso de **edición** ordinario (`FieldSecurity::editableFields()`, calculado sobre los roles con acceso de edición a la entidad — sin scope de fila, igual que `DataAccess::create()` cuando no hay una fila existente contra la cual acotar). Un campo sin permiso de edición se **omite**, nunca falla la operación entera — `RowMapper::toColumns()` es todo-o-nada a propósito para las escrituras normales, así que esta operación escribe directo por `EntityGatewayInterface::update()` en vez de reusarlo.

Detalle de implementación que vale la pena dejar escrito: anonimizar un campo `NOT NULL` no puede dejarlo en `NULL` (los nullable sí van a `null`), así que usa un placeholder por tipo — y para texto, `[Anonymized:<id>]`, con el id del propio registro incrustado. Es necesario: `xplaya_user.email` tiene `UNIQUE KEY`, y un placeholder fijo colisionaría al anonimizar un segundo usuario.

Cada llamada a cualquiera de las dos operaciones queda en `xplaya_data_privacy_log` (quién, cuándo, sobre qué registro, qué campos) — una tabla **insert-only**, sin columna `deleted` a propósito: una bitácora de auditoría editable no es una bitácora de auditoría.

Falta una sola cosa, y la dejo fuera de este cambio a propósito: **cómo se expone esto operativamente** — ¿comando de consola, ruta de API, ninguna de las dos todavía? `DataAccess` (el análogo más cercano) no tiene comandos de consola porque corre siempre como un actor concreto, y hoy no existe una forma de construir un `UserContext` fuera de un token de Symfony Security ya autenticado. Prefiero preguntarte esto antes de inventar una forma, en vez de exponerlo sin que lo hayas pedido.
