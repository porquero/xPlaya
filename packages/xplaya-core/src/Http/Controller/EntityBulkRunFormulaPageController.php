<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /entities/{type}/bulk-run-formula - segunda acción masiva de B031,
 * a pedido de Cristian: "agrega... la opción para ejecutar la
 * fórmula de la entidad en los registros seleccionados". Vuelve a
 * apoyarse en la escritura ya existente y ya permission-checked - acá
 * DataAccess::update() - en vez de inventar un camino de escritura nuevo:
 * cada id pasa por update($type, $id, [], $actor), con $changes VACÍO a
 * propósito.
 *
 * Un update() con $changes=[] no toca ningún campo de negocio - RowMapper::
 * toColumns() con un payload vacío no itera nada, $columns arranca
 * vacío - pero DataAccess::applyComputedFields() sigue corriendo igual
 * (B032, EntityMeta::$formula), armado con la fila COMPLETA ya existente
 * como $recordSource. En la práctica: recalcula los campos que la
 * fórmula de la entidad deriva, sin cambiar nada más - exactamente
 * "ejecutar la fórmula sobre los registros seleccionados", reusando la
 * misma resolución de permiso own/team fila por fila que cualquier otro
 * update() ya aplica (nunca un UPDATE masivo directo contra la tabla).
 *
 * Si la entidad no tiene ninguna fórmula configurada (EntityMeta::$formula
 * === null) esto es un no-op fila por fila - applyComputedFields() lo
 * corta antes de tocar nada -, pero ni siquiera se ofrece en
 * list.html.twig en ese caso (ver EntityListPageController::canRunFormula):
 * este chequeo temprano es solo defensa en profundidad ante un POST
 * armado a mano.
 *
 * Mismo criterio de lote que EntityBulkDeletePageController: un id fuera
 * de alcance de este actor, ya borrado, inexistente, o cuya fórmula
 * falla al evaluar para ESA fila puntual (FormulaException también
 * extiende AccessException, ver su propio docblock) cuenta como fallo sin
 * frenar el resto del lote. El aviso de error incluye el mensaje real de
 * cada fallo, agrupado por motivo (antes solo decía "sin permiso, ya no
 * existe o la fórmula falló", sin distinguir cuál de las tres).
 */
#[AsController]
final class EntityBulkRunFormulaPageController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/entities/{type}/bulk-run-formula', name: 'xplaya_entity_bulk_run_formula', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_bulk_run_formula', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        // Mismo patrón que EntityBulkDeletePageController: vuelve a la
        // misma página/búsqueda de la que partió.
        $redirectParams = ['type' => $type];
        $limit = $request->request->get('limit');
        if ($limit !== null && $limit !== '') {
            $redirectParams['limit'] = $limit;
        }
        $offset = $request->request->get('offset');
        if ($offset !== null && $offset !== '') {
            $redirectParams['offset'] = $offset;
        }
        $search = trim((string) $request->request->get('q', ''));
        if ($search !== '') {
            $redirectParams['q'] = $search;
        }

        /** @var array<int, string> $ids */
        $ids = array_values(array_filter(array_map(
            static fn (mixed $id): string => trim((string) $id),
            $request->request->all('ids'),
        ), static fn (string $id): bool => $id !== ''));

        if ($ids === []) {
            $request->getSession()->getFlashBag()->add('error', 'No se seleccionó ningún registro.');

            return new RedirectResponse($this->router->generate('xplaya_entity_list', $redirectParams));
        }

        if ($this->entities->get($type)->formula === null) {
            $request->getSession()->getFlashBag()->add('error', 'Esta entidad no tiene una fórmula configurada.');

            return new RedirectResponse($this->router->generate('xplaya_entity_list', $redirectParams));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $updated = 0;
        $failed = 0;
        // Motivo del fallo => cuántos registros fallaron por ese mismo
        // motivo. Una fórmula rota falla igual en todas las filas: agrupar
        // evita repetir el mismo mensaje N veces.
        /** @var array<string, int> $failureReasons */
        $failureReasons = [];
        foreach ($ids as $id) {
            try {
                $this->dataAccess->update($type, $id, [], $actor);
                ++$updated;
            } catch (AccessException $e) {
                ++$failed;
                $reason = trim($e->getMessage());
                if ($reason === '') {
                    $reason = 'sin detalle';
                }
                $failureReasons[$reason] = ($failureReasons[$reason] ?? 0) + 1;
            }
        }

        if ($updated > 0) {
            $request->getSession()->getFlashBag()->add('success', sprintf(
                'Fórmula ejecutada en %d registro%s.',
                $updated,
                $updated === 1 ? '' : 's',
            ));
        }
        if ($failed > 0) {
            // Los motivos más frecuentes primero; tope de 3 distintos para
            // que el aviso no ocupe media pantalla si cada fila falla por
            // algo diferente. El mensaje viaja tal cual lo trae la
            // excepción (mismo texto que ya muestra el formulario de
            // edición inline), Twig lo escapa al renderizar.
            arsort($failureReasons);
            $shown = array_slice($failureReasons, 0, 3, true);
            $parts = [];
            foreach ($shown as $reason => $count) {
                $parts[] = sprintf('%s (%d registro%s)', $reason, $count, $count === 1 ? '' : 's');
            }
            $hidden = count($failureReasons) - count($shown);

            $request->getSession()->getFlashBag()->add('error', sprintf(
                '%d registro%s no se pudo%s procesar. Motivo%s: %s%s',
                $failed,
                $failed === 1 ? '' : 's',
                $failed === 1 ? '' : 'n',
                count($shown) === 1 ? '' : 's',
                implode(' | ', $parts),
                $hidden > 0 ? sprintf(' | y %d motivo%s más', $hidden, $hidden === 1 ? '' : 's') : '',
            ));
        }

        return new RedirectResponse($this->router->generate('xplaya_entity_list', $redirectParams));
    }
}
