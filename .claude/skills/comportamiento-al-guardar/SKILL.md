---
name: comportamiento-al-guardar
description: Hace que algo ocurra al crear, editar o borrar un registro en xPlaya (calcular un campo, completar un valor, registrar una auditoría, avisar a otro sistema). Úsala cuando un requerimiento diga "cuando se guarde…", "al crear…" o "cada vez que cambie…".
---

# Comportamiento al guardar (hooks de ciclo de vida)

> **Commit base de esta receta:** `5b02d9b`. Lo marcado _(inferido)_ lo deduje leyendo el código. Contexto en `docs/EXTENDING.md`; símbolos en `docs/CODEMAP.md`.

## Lo primero: no existen hooks ni eventos

El núcleo **no despacha eventos de dominio** al crear, editar o borrar. No hay `EventSubscriber` al que engancharse para esto. Elige el mecanismo más simple que resuelva el requerimiento: fórmula, después regla automática y, solo al final, decorador.

| Necesito… | Usa | Costo |
|---|---|---|
| Un campo **derivado** de otros (total, nombre compuesto, sello de hora) | **Fórmula** de la entidad | Sin código, sin despliegue |
| Cambiar o crear **otros registros**, avisar a personas o a un sistema externo, bloquear o rechazar | **Regla automática** (`/admin/automations`) | Sin código |
| Algo que las reglas no cubren (log propio, lógica externa en PHP) | **Decorar `DataAccessInterface`** | Una clase en `Custom` |
| Rechazar un valor mal formado | **Validación del campo** (formato, patrón regex, Requerido, catálogo de lista) con `agregar-campo` | Sin código |

## Opción 1: fórmula de la entidad

Un solo script por entidad. Corre al **crear y al guardar**, antes de escribir, y si falla el guardado completo se aborta (no queda nada a medias).

- Una entrada por campo: `campoLógico: expresión`; la expresión puede seguir en las líneas siguientes mientras haya paréntesis abiertos o la línea no abra un campo nuevo. Se evalúan de arriba abajo y cada una ve el resultado de las anteriores. Las líneas vacías y las que empiezan con `#` se ignoran.
- Sintaxis: `ExpressionLanguage` de Symfony con un catálogo fijo de funciones: `upper`, `lower`, `trim`, `abs`, `round`, `coalesce`, `now`, `related`, y de texto `left`, `substr`, `word`, `len`, `replace`, `alnum`. Nada de PHP libre, bucles ni E/S.
- `related("nombreRelación")` lee el registro de una relación `belongsTo` con acceso elevado; el resultado no depende de quién guarda.
- Se configura en la web: `/admin/schema/entities/{Entidad}/formula` (`ROLE_ADMIN`). No hay comando de consola.
- Para recalcular registros ya existentes: acción masiva "Ejecutar fórmula" en el listado.

Ejemplo: sellar la hora de la primera vez que se guarda un registro, y armar un título (supone que la entidad tiene los campos `contactedAt`, `title`, `name` y `code`). `coalesce` devuelve el primer valor que no es nulo ni vacío; `now()` entrega la hora actual con formato de base de datos.

```
# Sella la fecha de contacto la primera vez; después la conserva.
contactedAt: coalesce(contactedAt, now())
# Título compuesto, siempre actualizado.
title: upper(trim(name)) ~ ' - ' ~ coalesce(code, 'S/C')
```

## Opción 2: regla automática

Se crea en `/admin/automations` (administrador o permiso `automationManage`), por entidad y evento: crear, modificar, borrar o por horario. Acciones: crear o actualizar registros, sumar o restar, total en el padre, recorrer relacionados, comentar, bloquear, desbloquear, rechazar el guardado, avisar (`notify`) y llamar a un conector. Puede ser atómica (si falla, se deshace todo) o eventual. Las programadas necesitan `xplaya:automation:run-scheduled` en cron.

## Opción 3: decorar `DataAccessInterface`

Es el mecanismo previsto para cambiar comportamiento del núcleo (`backend/src/Custom/Resources/config/services.yaml` lo documenta así). **Toda** operación de datos pasa por esa interfaz, de modo que un decorador ve todo: la API, las pantallas y los comandos.

### Pasos

1. Crea `backend/src/Custom/Access/AuditedDataAccess.php`: implementa **todos los métodos** de la interfaz (28 hoy) y delega en el decorado. Sobrescribe solo los que necesitas.
2. Declara la decoración en `backend/src/Custom/Resources/config/services.yaml`:

   ```yaml
       App\Custom\Access\AuditedDataAccess:
           decorates: Xplaya\Core\Access\Contract\DataAccessInterface
           arguments: ['@.inner']
   ```

3. `php bin/console cache:clear` y prueba.

### Ejemplo completo: registrar quién crea, edita y borra

```php
<?php

declare(strict_types=1);

namespace App\Custom\Access;

use Psr\Log\LoggerInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Query\AggregateCriteria;
use Xplaya\Core\Access\Query\AggregateResult;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\Query\ResultCollection;
use Xplaya\Core\Access\UserContext;

final class AuditedDataAccess implements DataAccessInterface
{
    public function __construct(
        private readonly DataAccessInterface $inner,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function create(string $entityType, array $data, UserContext $actor): string
    {
        $id = $this->inner->create($entityType, $data, $actor);
        $this->logger->info('record created', ['type' => $entityType, 'id' => $id, 'by' => $actor->userId]);

        return $id;
    }

    public function update(string $entityType, string $id, array $changes, UserContext $actor): void
    {
        $this->inner->update($entityType, $id, $changes, $actor);
        $this->logger->info('record updated', ['type' => $entityType, 'id' => $id, 'by' => $actor->userId, 'fields' => array_keys($changes)]);
    }

    public function delete(string $entityType, string $id, UserContext $actor): void
    {
        $this->inner->delete($entityType, $id, $actor);
        $this->logger->info('record deleted', ['type' => $entityType, 'id' => $id, 'by' => $actor->userId]);
    }

    // --- el resto solo delega ---

    public function find(string $entityType, string $id, UserContext $actor): ?array
    {
        return $this->inner->find($entityType, $id, $actor);
    }

    public function list(string $entityType, QueryCriteria $criteria, UserContext $actor): ResultCollection
    {
        return $this->inner->list($entityType, $criteria, $actor);
    }

    public function aggregate(string $entityType, AggregateCriteria $criteria, UserContext $actor): AggregateResult
    {
        return $this->inner->aggregate($entityType, $criteria, $actor);
    }

    public function listBehind(string $entityType, AggregateCriteria $criteria, int $limit, int $offset, UserContext $actor): ResultCollection
    {
        return $this->inner->listBehind($entityType, $criteria, $limit, $offset, $actor);
    }

    public function answerAction(string $entityType, string $id, array $changes, UserContext $actor): void
    {
        $this->inner->answerAction($entityType, $id, $changes, $actor);
    }

    public function editableFieldNames(string $entityType, string $id, UserContext $actor): array
    {
        return $this->inner->editableFieldNames($entityType, $id, $actor);
    }

    public function creatableFieldNames(string $entityType, UserContext $actor): array
    {
        return $this->inner->creatableFieldNames($entityType, $actor);
    }

    public function readableFieldNames(string $entityType, UserContext $actor): array
    {
        return $this->inner->readableFieldNames($entityType, $actor);
    }

    public function evaluatedDefaults(string $entityType, UserContext $actor): array
    {
        return $this->inner->evaluatedDefaults($entityType, $actor);
    }

    public function canEditAny(string $entityType, UserContext $actor): bool
    {
        return $this->inner->canEditAny($entityType, $actor);
    }

    public function canReadAny(string $entityType, UserContext $actor): bool
    {
        return $this->inner->canReadAny($entityType, $actor);
    }

    public function neighbours(string $entityType, string $id, UserContext $actor): array
    {
        return $this->inner->neighbours($entityType, $id, $actor);
    }

    public function canDeleteAny(string $entityType, UserContext $actor): bool
    {
        return $this->inner->canDeleteAny($entityType, $actor);
    }

    public function isDeletable(string $entityType, string $id, UserContext $actor): bool
    {
        return $this->inner->isDeletable($entityType, $id, $actor);
    }

    public function relate(string $sourceEntityType, string $sourceId, string $relationName, QueryCriteria $criteria, UserContext $actor): ResultCollection
    {
        return $this->inner->relate($sourceEntityType, $sourceId, $relationName, $criteria, $actor);
    }

    public function searchLabel(
        string $entityType,
        string $term,
        UserContext $actor,
        int $limit = 20,
        ?string $excludeRelatedToType = null,
        ?string $excludeRelatedToId = null,
        bool $onlyUnassignedTo = false,
        ?string $forEntityType = null,
        ?string $forRelation = null,
    ): ResultCollection {
        return $this->inner->searchLabel($entityType, $term, $actor, $limit, $excludeRelatedToType, $excludeRelatedToId, $onlyUnassignedTo, $forEntityType, $forRelation);
    }

    public function attachManyToMany(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        $this->inner->attachManyToMany($sourceEntityType, $sourceId, $relationName, $targetId, $actor);
    }

    public function detachManyToMany(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        $this->inner->detachManyToMany($sourceEntityType, $sourceId, $relationName, $targetId, $actor);
    }

    public function attachByForeignKey(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        $this->inner->attachByForeignKey($sourceEntityType, $sourceId, $relationName, $targetId, $actor);
    }

    public function detachByForeignKey(string $sourceEntityType, string $sourceId, string $relationName, string $targetId, UserContext $actor): void
    {
        $this->inner->detachByForeignKey($sourceEntityType, $sourceId, $relationName, $targetId, $actor);
    }

    public function lockedRelations(string $entityType, string $id, UserContext $actor): array
    {
        return $this->inner->lockedRelations($entityType, $id, $actor);
    }

    public function assertRelationUnlocked(string $entityType, string $id, string $relationName, UserContext $actor): void
    {
        $this->inner->assertRelationUnlocked($entityType, $id, $relationName, $actor);
    }

    public function isLocked(string $entityType, string $id, UserContext $actor): bool
    {
        return $this->inner->isLocked($entityType, $id, $actor);
    }

    public function lockedIds(string $entityType, array $ids): array
    {
        return $this->inner->lockedIds($entityType, $ids);
    }

    public function setLocked(string $entityType, string $id, bool $locked, UserContext $actor): void
    {
        $this->inner->setLocked($entityType, $id, $locked, $actor);
    }
}
```

### Qué debes saber antes de usarlo _(inferido salvo que se indique)_

- **`answerAction()` y `setLocked()` también escriben.** Si tu efecto debe verlos, sobrescríbelos.
- **El efecto ocurre después de que la escritura ya se confirmó** (la transacción vive dentro de `DataAccess::create()`). Si tu efecto falla, el registro ya existe. Si necesitas atomicidad, esto no la da: dilo al dueño.
- **No te saltes el permiso.** Delega siempre con el mismo `$actor`; no llames a `$inner` con otro actor "para poder leer".
- **No leas la base por tu cuenta.** Inyectar la conexión rompe la compilación (`ConnectionIsolationPass`). Si necesitas datos, pídelos a `$inner->find(...)` con el actor.
- **Las excepciones de acceso** (`AccessException` y subclases) deben propagarse sin modificar: la API las traduce a 403/404/422.
- **Decorar el alias está soportado** (leído en `DecoratorServicePass` de Symfony 7.4.17, líneas 70-74; la página de documentación no trata ese caso). Quien inyecta `DataAccessInterface` recibe tu decorador; quien inyectara la clase concreta `DataAccess` no pasaría por él. Hoy ningún consumidor del núcleo la inyecta. **No se ejecutó**: comprueba con un registro de prueba y `var/log/dev.log`.

## Archivos involucrados

| Archivo | Cambio |
|---|---|
| `backend/src/Custom/Access/AuditedDataAccess.php` | nuevo (opción 3) |
| `backend/src/Custom/Resources/config/services.yaml` | bloque `decorates:` (opción 3) |
| Fórmula | ninguno: se guarda en la base desde `/admin/schema/entities/{Entidad}/formula` |

Referencia del núcleo: `Access/DataAccess.php`, `Access/Automation/` y `Access/Contract/FormulaEvaluatorInterface.php` (líneas en `docs/CODEMAP.md`).

## Verificar

- **Fórmula:** crea un registro dejando vacío el campo derivado y comprueba que se calculó; edítalo y comprueba que se recalculó.
- **Regla automática:** guarda un registro que cumpla la condición y revisa el efecto y la lista de ejecuciones de la regla.
- **Decorador:** crea, edita y borra un registro y busca las tres líneas en `backend/var/log/dev.log`.
- Un usuario sin permiso debe seguir recibiendo acceso denegado (y no debe aparecer log de éxito).
- `vendor/bin/deptrac analyse` limpio.

## Qué no hacer

- No inventes un sistema de eventos en el núcleo ni edites `DataAccess` para agregar ganchos (regla 7).
- No uses una fórmula para efectos externos: solo asigna campos de la misma entidad.
- No pongas lógica de permisos en el decorador: vive en `Access/` y en ningún otro lugar.
