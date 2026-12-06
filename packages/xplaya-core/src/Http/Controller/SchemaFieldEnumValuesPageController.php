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
use Xplaya\Core\Access\Meta\EnumColor;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET/POST /admin/schema/entities/{entity}/fields/{field}/enum-values -
 * catálogo de valores de un campo "Lista" (B007,
 * SchemaSynchronizer::addEnumValue()/enumValuesForField()). GET lista el
 * catálogo actual; POST guarda TODO de un solo golpe
 * (SchemaSynchronizer::saveEnumValues() - B046): las etiquetas
 * editadas de las filas ya cargadas MÁS, opcionalmente, un valor nuevo, un
 * único botón "Guardar" para las dos cosas (antes eran un POST por fila
 * más uno aparte para "Agregar valor" - UX confusa que Cristian encontró
 * en vivo). "Borrar" sigue siendo su propio botón/controlador
 * (SchemaFieldEnumValueDeleteController) pero vive DENTRO del mismo
 * <form> que "Guardar", vía formaction + su propio name="_csrf_token" en
 * el botón (mismo patrón que las acciones masivas de B031/B033, nunca un
 * <form> anidado dentro de otro).
 *
 * Un campo deprecated se muestra igual (de solo lectura, sin ningún
 * formulario) - mismo criterio que SchemaEditFieldPageController.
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
                'newValue' => ['value' => '', 'label' => '', 'color' => ''],
                'presetColors' => EnumColor::PRESETS,
                'error' => null,
                'deprecated' => $current['deprecated'],
                'otherEntities' => $this->otherEntities($entity),
                'responseFields' => $this->responseFields($entity, $field),
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_field_enum_values_save', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        /** @var array<string, string> $labels */
        $labels = $request->request->all('labels');
        /** @var array<string, string> $colors */
        $colors = $request->request->all('colors');
        $newValue = [
            'value' => trim((string) $request->request->get('value', '')),
            'label' => trim((string) $request->request->get('label', '')),
            'color' => trim((string) $request->request->get('color', '')),
        ];

        try {
            $this->synchronizer->saveEnumValues($entity, $field, $labels, $newValue['value'], $newValue['label'], $colors, $newValue['color']);

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_field_enum_values', ['entity' => $entity, 'field' => $field]));
        } catch (\LogicException|\InvalidArgumentException $e) {
            // Lo que se re-renderiza no es la base (nada se escribió,
            // saveEnumValues() valida todo antes de tocarla) sino lo que
            // el administrador tenía tipeado al hacer click en "Guardar"
            // - para que un error no le borre la edición a mitad de
            // camino.
            $values = array_map(
                static fn (array $row): array => [
                    'id' => $row['id'],
                    'value' => $row['value'],
                    'label' => $labels[$row['id']] ?? $row['label'],
                    'color' => $colors[$row['id']] ?? $row['color'],
                ],
                $this->synchronizer->enumValuesForField($entity, $field),
            );

            return new Response($this->twig->render('@XplayaCore/admin/schema/field_enum_values.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'values' => $values,
                'newValue' => $newValue,
                'presetColors' => EnumColor::PRESETS,
                'error' => $e->getMessage(),
                'deprecated' => $current['deprecated'],
                'otherEntities' => $this->otherEntities($entity),
                'responseFields' => $this->responseFields($entity, $field),
            ]));
        }
    }

    /**
     * Text fields of the entity that can hold the answer of an action
     * palette: not the palette itself, not deprecated, and not already the
     * answer field of another palette.
     *
     * @return array<int, string> logical names, alphabetical
     */
    private function responseFields(string $entity, string $field): array
    {
        $meta = $this->entities->get($entity);
        $taken = [];
        foreach ($meta->fields as $other) {
            if ($other->logicalName !== $field && $other->actionsTarget !== null) {
                $taken[$other->actionsTarget] = true;
            }
        }

        $names = [];
        foreach ($meta->fields as $candidate) {
            if ($candidate->logicalName === $field || isset($taken[$candidate->logicalName])) {
                continue;
            }
            if ($candidate->type !== FieldType::String && $candidate->type !== FieldType::Text) {
                continue;
            }
            $names[] = $candidate->logicalName;
        }
        sort($names);

        return $names;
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
