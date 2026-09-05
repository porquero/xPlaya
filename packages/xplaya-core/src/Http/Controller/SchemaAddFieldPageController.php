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
 * GET/POST /admin/schema/entities/{entity}/fields/new - el equivalente web
 * de xplaya:schema:add-field (docs/10 §7), sobre el mismo
 * SchemaSynchronizer::addField() que el comando de consola. La lista de
 * tipos ofrecidos es el mismo filtro que ya hace AddFieldCommand
 * (FieldType::Id siempre sintetizado, FieldType::Enum sin catálogo de
 * valores todavía - docs/10 §7) para no ofrecer en el formulario algo que
 * el propio SchemaSynchronizer va a rechazar de todas formas.
 */
#[AsController]
final class SchemaAddFieldPageController
{
    /** @var array<int, FieldType> */
    private const UNSUPPORTED_TYPES = [FieldType::Id, FieldType::Enum];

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

    #[Route(path: '/admin/schema/entities/{entity}/fields/new', name: 'xplaya_admin_schema_field_new', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        // Falla antes, y con un mensaje claro, en vez de dejar que se entere
        // recién al enviar el formulario entero. null = nunca se habilitó
        // (docs/17 §5); false = se habilitó y después se deshabilitó
        // (docs/18, SchemaSynchronizer::setCustomizable()) - dos mensajes
        // distintos porque la salida ("habilitala" vs. "rehabilitala") es
        // distinta.
        $customizable = $this->synchronizer->isCustomizable($entity);
        if ($customizable !== true) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_new.html.twig', [
                'entity' => $entity,
                'typeOptions' => [],
                'values' => ['field' => '', 'column' => '', 'type' => '', 'notNull' => false, 'default' => '', 'personalData' => false],
                'error' => null,
                'unmanaged' => $customizable === null,
                'disabled' => $customizable === false,
            ]), 422);
        }

        $typeOptions = $this->typeOptions();

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_new.html.twig', [
                'entity' => $entity,
                'typeOptions' => $typeOptions,
                'values' => ['field' => '', 'column' => '', 'type' => '', 'notNull' => false, 'default' => '', 'personalData' => false],
                'error' => null,
                'unmanaged' => false,
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_add_field', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $values = [
            'field' => trim((string) $request->request->get('field', '')),
            'column' => trim((string) $request->request->get('column', '')),
            'type' => (string) $request->request->get('type', ''),
            'notNull' => $request->request->has('notNull'),
            'default' => (string) $request->request->get('default', ''),
            'personalData' => $request->request->has('personalData'),
        ];

        $type = FieldType::tryFrom($values['type']);
        $error = null;

        if ($type === null || in_array($type, self::UNSUPPORTED_TYPES, true)) {
            $error = sprintf('Tipo de campo desconocido o no soportado: "%s".', $values['type']);
        }

        if ($error === null) {
            try {
                $this->synchronizer->addField(
                    $entity,
                    $values['field'],
                    $values['column'],
                    $type,
                    nullable: !$values['notNull'],
                    defaultValue: $values['default'] === '' ? null : $values['default'],
                    isPersonalData: $values['personalData'],
                );

                return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
            } catch (\LogicException|\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/field_new.html.twig', [
            'entity' => $entity,
            'typeOptions' => $typeOptions,
            'values' => $values,
            'error' => $error,
        ]));
    }

    /** @return array<int, array{value: string, label: string}> */
    private function typeOptions(): array
    {
        $options = [];
        foreach (FieldType::cases() as $type) {
            if (in_array($type, self::UNSUPPORTED_TYPES, true)) {
                continue;
            }

            $options[] = ['value' => $type->value, 'label' => self::TYPE_LABELS[$type->value] ?? $type->value];
        }

        return $options;
    }
}
