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
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET/POST /admin/schema/entities/{entity}/fields/{field}/change-type
 * (B008) - el equivalente web de
 * `xplaya:schema:change-field-type`: arranca el
 * expand-and-contract sobre SchemaSynchronizer::changeFieldType(), el
 * mismo motor que ya usa la consola. Solo ofrece, en el <select>, los
 * tipos que SUPPORTED_TYPE_TRANSITIONS realmente acepta para el tipo
 * actual del campo (SchemaSynchronizer::allowedTypeTransitions()) - mismo
 * criterio que SchemaAddFieldPageController ya aplica con
 * FieldType::Id/Enum, para no ofrecer una conversión que el propio
 * SchemaSynchronizer va a rechazar de todas formas.
 *
 * Pedido explícito de Cristian: el formulario NO deja tocar el nombre
 * lógico ni la columna del campo nuevo - lo único que un administrador
 * elige es el tipo de destino. deriveNewFieldNaming() los sintetiza
 * (sufijo con el nombre del FieldType nuevo), así que "cambiar el tipo"
 * se siente como una operación de un solo campo aunque por debajo siga
 * siendo el expand-and-contract con dos filas de
 * field_definition. Un choque de nombre (poco probable, pero posible si
 * ya existe un intento anterior sin contraer) lo rechaza
 * changeFieldType() igual que cualquier otro \LogicException - se
 * muestra como error, no se evita de antemano.
 *
 * Un campo ya deprecated, o cuyo tipo todavía no tiene ninguna conversión
 * soportada, se muestra sin formulario - mismo patrón que
 * SchemaEditFieldPageController usa para un campo deprecated. Al
 * terminar, redirige a la página del job (SchemaTypeChangeJobPageController)
 * en vez de al detalle de la entidad, porque lo que sigue - ver el
 * backfill, confirmar la contracción - pasa ahí, no acá.
 */
#[AsController]
final class SchemaFieldTypeChangePageController
{
    private const TYPE_LABELS = [
        'string' => 'Texto corto',
        'text' => 'Texto largo',
        'int' => 'Número entero',
        'decimal' => 'Decimal',
        'bool' => 'Sí / No',
        'datetime' => 'Fecha y hora',
    ];

    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/fields/{field}/change-type', name: 'xplaya_admin_schema_field_type_change', methods: ['GET', 'POST'])]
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

        $oldType = FieldType::from($current['type']);
        $allowedTypes = $this->synchronizer->allowedTypeTransitions($oldType);
        $typeOptions = $this->typeOptions($allowedTypes);

        if ($current['deprecated'] || $allowedTypes === []) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_type_change.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'typeOptions' => [],
                'values' => ['newType' => ''],
                'error' => null,
                'deprecated' => $current['deprecated'],
                'noTransitions' => !$current['deprecated'] && $allowedTypes === [],
            ]), 422);
        }

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_type_change.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'typeOptions' => $typeOptions,
                'values' => ['newType' => ''],
                'error' => null,
                'deprecated' => false,
                'noTransitions' => false,
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_field_type_change', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $values = [
            'newType' => (string) $request->request->get('newType', ''),
        ];

        $newType = FieldType::tryFrom($values['newType']);
        $error = null;

        if ($newType === null || !in_array($newType, $allowedTypes, true)) {
            $error = sprintf('Tipo de destino desconocido o no permitido: "%s".', $values['newType']);
        }

        if ($error === null) {
            try {
                $naming = self::deriveNewFieldNaming($current['logicalName'], $current['columnName'], $newType);

                $jobId = $this->synchronizer->changeFieldType(
                    $entity,
                    $field,
                    $naming['logicalName'],
                    $naming['columnName'],
                    $newType,
                );

                $request->getSession()->getFlashBag()->add(
                    'success',
                    sprintf('Cambio de tipo iniciado para "%s" - backfill en curso.', $field),
                );

                return new RedirectResponse($this->router->generate('xplaya_admin_schema_type_change_job', [
                    'entity' => $entity,
                    'job' => $jobId,
                ]));
            } catch (\LogicException|\InvalidArgumentException|\RuntimeException $e) {
                $error = $e->getMessage();
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/field_type_change.html.twig', [
            'entity' => $entity,
            'field' => $field,
            'current' => $current,
            'typeOptions' => $typeOptions,
            'values' => $values,
            'error' => $error,
            'deprecated' => false,
            'noTransitions' => false,
        ]));
    }

    /**
     * @param list<FieldType> $allowedTypes
     * @return array<int, array{value: string, label: string}>
     */
    private function typeOptions(array $allowedTypes): array
    {
        $options = [];
        foreach ($allowedTypes as $type) {
            $options[] = ['value' => $type->value, 'label' => self::TYPE_LABELS[$type->value] ?? $type->value];
        }

        return $options;
    }

    /**
     * Sintetiza el nombre lógico y la columna del campo nuevo a partir del
     * viejo y del tipo elegido - es lo único que reemplaza a los <input>
     * "Nuevo nombre lógico"/"Nueva columna física" que este formulario ya
     * no muestra (pedido de Cristian: solo se elige el tipo). Mismo estilo
     * que ya usan los ejemplos y los tests
     * (`amount` + Decimal -> `amountDecimal`/`amount_decimal`).
     *
     * @return array{logicalName: string, columnName: string}
     */
    private static function deriveNewFieldNaming(string $oldLogicalName, string $oldColumnName, FieldType $newType): array
    {
        return [
            'logicalName' => $oldLogicalName . $newType->name,
            'columnName' => $oldColumnName . '_' . $newType->value,
        ];
    }
}
