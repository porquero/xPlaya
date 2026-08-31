# xPlaya — instrucciones para asistentes de IA

Motor CRM propio sobre Symfony 7.4 LTS, con un sistema de permisos granular.
Reemplaza la dependencia de EspoCRM (AGPL-3.0) en el producto Autofocus de
Playa SPA. Despliegue: una instancia por cliente.

Antes de proponer cambios de arquitectura, lee `docs/00-decisiones-y-contrapuntos.md`
y `docs/07-propuesta-symfony.md`. Muchas decisiones que parecen arbitrarias
están razonadas ahí, con sus contrapuntos y sus fuentes.

## Reglas que no se negocian

1. **Todo acceso a datos pasa por `DataAccess`.** Ningún servicio, comando,
   controlador, plugin ni herramienta de BI construye su propio SQL de
   negocio. No es una convención: `ConnectionIsolationPass` hace fallar la
   compilación del contenedor si alguien se inyecta la conexión fuera de la
   allowlist. Si crees necesitar una excepción, casi seguro no la necesitas.

2. **El enmascarado de campos se calcula SOLO sobre los roles que dan acceso
   a esa fila puntual** (`ScopeResolver::rolesWithAccessToRow()`), nunca sobre
   la lista completa de roles del actor. Pasar la lista completa filtra campos
   sensibles entre registros. Hay un test que lo demuestra
   (`tests/Integration/AccessLayerTest.php`).

3. **Varios roles se combinan por UNIÓN de predicados, jamás por "me quedo con
   el nivel más alto".** Quedarse con el mayor pierde registros `own` cuando el
   actor también tiene un rol `team` que no cubre ese registro.

4. **Los permisos de campo por omisión los decide el CAMPO, no el rol.**
   `FieldVisibility::Standard` se ve salvo que un rol lo niegue;
   `Sensitive` no se ve salvo que un rol lo habilite; `System` se ve siempre
   y `Internal` nunca sale. Si agregas un campo que no debería ver
   cualquiera, márcalo `Sensitive` en su `{Entity}Definition.php` — no
   confíes en que alguien configure el rol después. Ver docs/08.

5. **Nombres: camelCase para el nombre lógico, snake_case para la columna.**
   Todo lo que no sea la capa de persistencia habla camelCase — incluidos
   `role_permission_field.field` y las claves de i18n. La traducción ocurre
   solo en `EntityDefinition::columnFor()` / `logicalNameFor()`. Nunca
   escribas un nombre de columna a mano fuera de `Infrastructure/`.

6. **Nada en `packages/xplaya-core/` puede depender de `backend/src/Custom/`.**
   La dependencia es de una sola vía, siempre. `deptrac.yaml` lo verifica.

7. **Sin llaves foráneas en el esquema**, a propósito (ver docs/02). La
   integridad referencial es responsabilidad de la capa de acceso. No agregues
   una FK "para estar seguros".

8. **Borrado lógico**: `deleted = 1`, nunca `DELETE`.

## Dónde va cada cosa

| Quiero... | Va en |
|---|---|
| Una entidad nueva del sistema base | `packages/xplaya-core/src/Domain/Entity/` |
| Una entidad de un cliente concreto | `backend/src/Custom/Entity/` (se autoetiqueta) |
| Cambiar comportamiento del núcleo desde un cliente | decorar el servicio, nunca editar core |
| Lógica de permisos | `packages/xplaya-core/src/Access/` y en ningún otro lugar |
| SQL | `packages/xplaya-core/src/Infrastructure/Persistence/` y en ningún otro lugar |
| Etiquetas visibles para el usuario | `packages/xplaya-core/src/Resources/i18n/{locale}/` |

## Idiomas

Código, tablas, columnas, clases y comentarios de código: **inglés**, siempre.
Los documentos de `docs/` y este archivo: **español** (son para leer y decidir,
no para ejecutar).

## Estado actual

Implementado y verificado contra MariaDB real: esquema, motor de permisos
(`ScopeResolver`, `FieldSecurity`), definiciones de entidad, cableado de
Symfony, y **`DataAccess` completo** (find/list/create/update/delete/relate,
con enmascarado por fila, herencia de `createdBy`/`assignedUser`/`teams`,
relink por upsert y re-evaluación del ACL en cada salto de relación).

**Falta**: autenticación, capa HTTP/API, UI, y el Entity Manager dinámico.
No inventes que existen.
