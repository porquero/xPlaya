<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET/POST /admin/schema/entities/{entity}/fields/{field}/enum-values -
 * catálogo de valores de un campo "Lista" (B007,
 * SchemaSynchronizer::addEnumValue()/enumValuesForField()). GET lista el
 * catálogo actual y muestra el formulario para agregar un valor; POST
 * agrega uno. Editar la etiqueta de un valor existente o borrarlo son
 * controladores aparte (SchemaFieldEnumValueEditController/
 * SchemaFieldEnumValueDeleteController), mismo criterio que el resto de
 * /admin/schema: un botón, un controlador.
 *
 * Un campo deprecated se muestra igual (de solo lectura, sin el
 * formulario de agregar) - mismo criterio que SchemaEditFieldPageController.
 */
#[AsController]
final class SchemaFieldEnumValuesPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/fields/{field}/enum-values', name: 'xplaya_admin_schema_field_enum_values', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, string $field, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        try {
            $current = $this->synchronizer->findFieldForEdit($entity, $field);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        if ($current['type'] !== 'enum') {
            throw new NotFoundHttpException(sprintf('"%s" no es un campo de tipo "Lista".', $field));
        }

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_enum_values.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'values' => $this->synchronizer->enumValuesForField($entity, $field),
                'newValue' => ['value' => '', 'label' => ''],
                'error' => null,
                'deprecated' => $current['deprecated'],
                'otherEntities' => $this->otherEntities($entity),
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_field_enum_value_add', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $newValue = [
            'value' => trim((string) $request->request->get('value', '')),
            'label' => trim((string) $request->request->get('label', '')),
        ];

        try {
            $this->synchronizer->addEnumValue($entity, $field, $newValue['value'], $newValue['label']);

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_field_enum_values', ['entity' => $entity, 'field' => $field]));
        } catch (\LogicException|\InvalidArgumentException $e) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_enum_values.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'values' => $this->synchronizer->enumValuesForField($entity, $field),
                'newValue' => $newValue,
                'error' => $e->getMessage(),
                'deprecated' => $current['deprecated'],
                'otherEntities' => $this->otherEntities($entity),
            ]));
        }
    }

    /**
     * Candidatas para "Origen de las opciones" (B034) - mismo criterio que
     * SchemaAddRelationPageController: cualquier entidad reconocida menos
     * $entity misma, alfabético. Excluir la propia entidad es una decisión
     * deliberada de consistencia con esa pantalla hermana, no una
     * limitación técnica real - nada impediría un lookup contra la misma
     * entidad (p. ej. una "Categoría padre"), pero eso queda para cuando
     * alguien lo pida.
     *
     * @return array<int, string>
     */
    private function otherEntities(string $entity): array
    {
        $names = array_values(array_filter(
            array_keys($this->entities->all()),
            static fn (string $name): bool => $name !== $entity,
        ));
        sort($names);

        return $names;
    }
}
