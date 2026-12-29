---
name: agregar-endpoint
description: Agrega un endpoint HTTP propio (JSON) a una instancia de xPlaya, en backend/src/Custom, con autenticación, permisos del motor y errores traducidos. Úsala cuando un requerimiento pida una integración o consulta que la API genérica /api/entities no cubre.
---

# Agregar un endpoint propio

> **Commit base de esta receta:** `5b02d9b`. Lo marcado _(inferido)_ lo deduje leyendo el código. Contexto en `docs/EXTENDING.md`; símbolos en `docs/CODEMAP.md`.

## Cuándo usarla

Cuando se necesita una URL con lógica propia (una búsqueda compuesta, un reporte, una acción para un sistema externo). **Antes de escribir código**, comprueba si `GET|POST /api/entities/{type}` y `GET|PATCH|DELETE /api/entities/{type}/{id}` ya lo resuelven: lista, filtra por igualdad y busca con `search`.

## Restricciones que condicionan el diseño

- **Todo dato pasa por `DataAccessInterface`.** Tu controlador no puede inyectar la conexión ni el PDO: el contenedor no compila (`ConnectionIsolationPass`). Tampoco escribas SQL.
- `Custom` solo puede importar `Access`, `Schema` y `Security` del núcleo (`deptrac.yaml`). **No importes** `Admin`, `Http`, `Infrastructure` ni `Command`.
- El permiso real lo decide `DataAccess` (alcance de fila y campos visibles). Tu endpoint no vuelve a comprobarlo; solo exige estar autenticado.
- `access_control` solo exige credencial en `/api/`. Fuera de esa ruta, un controlador sin `#[IsGranted]` queda abierto; declara el atributo siempre.

## Pasos

1. **Crea el controlador** en `backend/src/Custom/Http/Controller/`. Es invocable, con `#[AsController]`, `#[Route]` e `#[IsGranted]`. Obtén el actor con `UserContextFactory::fromToken()` y llama a `DataAccessInterface`.
2. **Importa las rutas.** `backend/config/routes.yaml` solo importa el núcleo. Agrega:

   ```yaml
   custom_http:
       resource: '../src/Custom/Http/Controller/'
       type: attribute
   ```

3. **No registres el servicio:** `backend/src/Custom/Resources/config/services.yaml` registra todo `App\Custom\` con `autowire` y `autoconfigure`.
4. **Limpia la caché** del contenedor: `php bin/console cache:clear`.
5. **Pruébalo** (sección Verificar).

## Archivos involucrados

| Archivo | Cambio |
|---|---|
| `backend/src/Custom/Http/Controller/<Nombre>Controller.php` | nuevo |
| `backend/config/routes.yaml` | un bloque de importación, una sola vez |

Modelos del núcleo para copiar la forma: `Http/Controller/FindEntityController.php` (API) y `Http/Controller/EntityListPageController.php` (pantalla).

## Autenticación según la ruta

- **Bajo `/api/`**: firewall `api`, sin estado, con token de una credencial de servicio (`Authorization: Bearer <token>`, _el valor por defecto de Symfony para `access_token`_). Además, `ApiExceptionListener` convierte `AccessDeniedException` en 403, `UnknownEntityException` en 404 y las demás excepciones de acceso en 422.
- **Fuera de `/api/`**: firewall `main`, con sesión del navegador. Las excepciones **no** se traducen: captúralas tú.

## Ejemplo completo: búsqueda de cuentas para una integración

`backend/src/Custom/Http/Controller/AccountSearchController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Custom\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Security\UserContextFactory;

#[AsController]
final class AccountSearchController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/api/custom/accounts/search', name: 'custom_accounts_search', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): JsonResponse
    {
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $result = $this->dataAccess->list(
            'Account',
            new QueryCriteria(search: (string) $request->query->get('q', ''), limit: 20),
            $actor,
        );

        return new JsonResponse(['total' => $result->total, 'rows' => $result->rows]);
    }
}
```

Credencial y llamada de prueba:

```
php bin/console xplaya:api-credential:create "Integración de prueba" "<NombreDeUnRolExistente>"
curl -H "Authorization: Bearer <token>" "http://127.0.0.1:8000/api/custom/accounts/search?q=acme"
```

El rol de la credencial debe tener permiso de lectura sobre `Account` (receta `configurar-permiso`); si no, la respuesta es 403.

## Verificar

- Sin token: la respuesta no es 200.
- Con token de un rol sin permiso de lectura: 403.
- Con token de un rol con permiso `own` o `team`: devuelve **solo** las filas de su alcance, y sin los campos que ese rol no puede leer.
- `vendor/bin/deptrac analyse` no reporta violaciones.

## Qué no hacer

- No inyectes `Doctrine\DBAL\Connection` ni `\PDO`: el contenedor deja de compilar.
- No uses `QueryCriteria::$filters` para filtros que no sean igualdad simple: no hay otros operadores.
- No edites el núcleo para agregar tu ruta.
- No devuelvas datos de otra fuente "porque es más rápido": rompe el modelo de permisos.

## Páginas HTML _(inferido)_

El núcleo registra su namespace Twig `@XplayaCore` a mano (`backend/config/packages/twig.yaml`). Una página tuya usaría el directorio de plantillas por defecto de Symfony (`backend/templates/`, hoy inexistente) y podría extender `@XplayaCore/_app_layout.html.twig`. No lo verifiqué ejecutando; si el requerimiento pide HTML, confirma antes con el dueño.
