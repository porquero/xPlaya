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

## Lo que falta de este eje, y no hice a propósito

La marca por sí sola no hace nada todavía. Para que sirva faltan tres piezas, y **ninguna la voy a construir sin que la pidas**, porque cada una es una decisión de producto:

1. **Un permiso de rol propio** (`dataPrivacy` a nivel de rol, no de entidad ni de campo) que habilite ver y borrar datos personales. Requiere una columna o tabla nueva: hoy `role_permission` es por entidad y acción, y esto no es ninguna de las dos.
2. **La operación "ver datos personales" de un registro** — reúne los campos marcados de ese registro en una vista aparte, que es lo que permite responder a una solicitud de acceso.
3. **La operación de borrado** — anonimizar los campos marcados dejando el registro. En Espo exige además permiso de edición sobre esos campos, o sea que los dos ejes se componen: necesitas el permiso de privacidad *y* el permiso de campo.

Además hay una pregunta que no es técnica y que conviene contestar antes de construir: qué normativa te aplica de verdad. Para clientes chilenos es la Ley 21.719, que entró en vigencia con obligaciones bastante concretas sobre acceso, rectificación y supresión. Eso define si el borrado tiene que ser anonimización o eliminación real, y qué registro de la operación hay que conservar — y de eso depende cómo se diseñan las tres piezas de arriba. No es algo que deba resolver yo por defecto.
