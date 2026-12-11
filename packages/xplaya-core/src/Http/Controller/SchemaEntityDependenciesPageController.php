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
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\DependencyOperator;
use Xplaya\Core\Access\Meta\FieldDependency;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\RecordLabel;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET/POST /admin/schema/entities/{entity}/dependencies - reglas "este campo
 * solo se muestra / es obligatorio cuando aquel campo tiene tal valor".
 *
 * Un solo "Guardar" para todas las reglas de la entidad
 * (SchemaSynchronizer::setFieldDependencies() reemplaza el conjunto
 * entero). Lo que se puede comparar sale siempre del campo de referencia:
 * los valores de su catálogo, Sí/No, los registros de su entidad fuente, o
 * solo "vacío / con valor" para cualquier otro tipo. El servidor revalida
 * todo; la pantalla solo ofrece opciones válidas.
 */
#[AsController]
final class SchemaEntityDependenciesPageController
{
    private const OPERATOR_LABELS = [
        'equals' => 'es',
        'in' => 'es alguno de',
        'notIn' => 'no es ninguno de',
        'empty' => 'está vacío',
        'notEmpty' => 'tiene valor',
    ];

    private const MAX_SOURCE_OPTIONS = 200;

    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly DataAccessInterface $dataAccess,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Labels $labels,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/dependencies', name: 'xplaya_admin_schema_entity_dependencies', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $meta = $this->entities->get($entity);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        if (!$request->isMethod('POST')) {
            return $this->render($meta, $actor, array_map(static fn ($rule): array => $rule->toStoredArray(), $meta->fieldDependencies), null);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_dependencies', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $rules = $this->parseRules($request);

        try {
            $this->assertSourceRecordsExist($meta, $rules, $actor);
            $this->synchronizer->setFieldDependencies($entity, $rules);

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
        } catch (\LogicException|\InvalidArgumentException $e) {
            return $this->render($meta, $actor, $rules, $this->readableMessage($meta, $e->getMessage()));
        }
    }

    /**
     * Los mensajes del sincronizador nombran los campos por su nombre
     * lógico entre comillas; aquí se muestran con la etiqueta visible.
     */
    private function readableMessage(EntityMeta $meta, string $message): string
    {
        foreach ($meta->fields as $field) {
            $message = str_replace(
                '"' . $field->logicalName . '"',
                '"' . $this->labels->field($meta->name, $field->logicalName) . '"',
                $message,
            );
        }

        return $message;
    }

    /**
     * Las filas en blanco (sin campo afectado ni de referencia) se ignoran:
     * son el residuo de "Agregar regla" sin llenar.
     *
     * @return array<int, array{targetField: string, effect: string, controllerField: string, operator: string, values: array<int, string>}>
     */
    private function parseRules(Request $request): array
    {
        $rules = [];
        foreach ($request->request->all('rules') as $row) {
            if (!is_array($row)) {
                continue;
            }

            $target = (string) ($row['targetField'] ?? '');
            $controller = (string) ($row['controllerField'] ?? '');
            if ($target === '' && $controller === '') {
                continue;
            }

            $rules[] = [
                'targetField' => $target,
                'effect' => (string) ($row['effect'] ?? ''),
                'controllerField' => $controller,
                'operator' => (string) ($row['operator'] ?? ''),
                'values' => array_values(array_filter(
                    array_map('strval', (array) ($row['values'] ?? [])),
                    static fn (string $v): bool => $v !== '',
                )),
            ];
        }

        return $rules;
    }

    /**
     * Para un campo Lista con entidad fuente, cada valor debe ser un
     * registro que este administrador pueda leer: SchemaSynchronizer no lee
     * registros, así que esa comprobación vive aquí.
     *
     * @param array<int, array{controllerField: string, values: array<int, string>}> $rules
     */
    private function assertSourceRecordsExist(EntityMeta $meta, array $rules, UserContext $actor): void
    {
        foreach ($rules as $rule) {
            $controller = $meta->fieldByLogicalName($rule['controllerField']);
            if ($controller === null || $controller->type !== FieldType::Enum || $controller->enumSourceEntity === null) {
                continue;
            }

            foreach ($rule['values'] as $id) {
                try {
                    $found = $this->dataAccess->find($controller->enumSourceEntity, $id, $actor);
                } catch (AccessException) {
                    $found = null;
                }

                if ($found === null) {
                    throw new \LogicException(sprintf('Uno de los valores elegidos para "%s" ya no existe.', $this->labels->field($meta->name, $controller->logicalName)));
                }
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     */
    private function render(EntityMeta $meta, UserContext $actor, array $rules, ?string $error): Response
    {
        $candidates = $this->candidates($meta, $actor);

        return new Response($this->twig->render('@XplayaCore/admin/schema/entity_dependencies.html.twig', [
            'meta' => $meta,
            'rules' => $rules,
            'candidates' => $candidates,
            'targets' => array_values(array_filter($candidates, static fn (array $c): bool => $c['isTarget'])),
            'relationTargets' => $this->relationTargets($meta),
            'operatorLabels' => self::OPERATOR_LABELS,
            'error' => $error,
        ]));
    }

    /**
     * Registros relacionados que se pueden dejar de solo lectura: los de las
     * relaciones que declaró un administrador y que se muestran como panel
     * o campo del registro (las hardcodeadas ya tienen su propia pantalla).
     *
     * @return array<int, array{name: string, label: string}>
     */
    private function relationTargets(EntityMeta $meta): array
    {
        $result = [];
        foreach ($meta->relations as $relation) {
            if (!$relation->isManaged || $meta->fieldByLogicalName($relation->name) !== null) {
                continue;
            }

            $lockable = match ($relation->type) {
                RelationType::HasMany => $relation->viaTable === null,
                RelationType::ManyToMany => $relation->viaTable !== null,
                RelationType::HasOne => true,
                default => false,
            };

            if ($lockable) {
                $result[] = ['name' => $relation->name, 'label' => $this->labels->field($meta->name, $relation->name)];
            }
        }

        return $result;
    }

    /**
     * Un descriptor por campo: etiqueta, qué operadores admite y entre qué
     * valores se puede elegir (el conjunto posible de ese campo).
     *
     * @return array<int, array{name: string, label: string, isTarget: bool, operators: array<int, string>, options: array<int, array{value: string, label: string}>}>
     */
    private function candidates(EntityMeta $meta, UserContext $actor): array
    {
        // Primera opción: no depende de ningún campo sino de si el registro
        // se está creando o ya se guardó.
        $result = [[
            'name' => FieldDependency::RECORD_STATE,
            'label' => $this->labels->resolve('Ui.estadoDelRegistro', 'Estado del registro'),
            'isTarget' => false,
            'operators' => [DependencyOperator::Equals->value],
            'options' => [
                ['value' => FieldDependency::STATE_NEW, 'label' => $this->labels->resolve('Ui.registroRecienCreado', 'Recién creado (aún sin guardar)')],
                ['value' => FieldDependency::STATE_SAVED, 'label' => $this->labels->resolve('Ui.registroYaGuardado', 'Ya guardado')],
            ],
        ]];
        foreach ($meta->fields as $field) {
            if ($field->visibility !== FieldVisibility::Standard) {
                continue;
            }

            [$operators, $options] = $this->conditionSet($field, $actor);

            $result[] = [
                'name' => $field->logicalName,
                'label' => $this->labels->field($meta->name, $field->logicalName),
                'isTarget' => true,
                'operators' => array_map(static fn (DependencyOperator $o): string => $o->value, $operators),
                'options' => $options,
            ];
        }

        return $result;
    }

    /**
     * @return array{0: array<int, DependencyOperator>, 1: array<int, array{value: string, label: string}>}
     */
    private function conditionSet(FieldDefinition $field, UserContext $actor): array
    {
        if ($field->type === FieldType::Bool) {
            return [[DependencyOperator::Equals], [['value' => '1', 'label' => 'Sí'], ['value' => '0', 'label' => 'No']]];
        }

        if ($field->type === FieldType::Enum && $field->enumOptions !== []) {
            return [
                [DependencyOperator::Equals, DependencyOperator::In, DependencyOperator::NotIn, DependencyOperator::Empty, DependencyOperator::NotEmpty],
                array_map(static fn ($o): array => ['value' => $o->value, 'label' => $o->label], $field->enumOptions),
            ];
        }

        if ($field->type === FieldType::Enum && $field->enumSourceEntity !== null && $this->entities->has($field->enumSourceEntity)) {
            $target = $this->entities->get($field->enumSourceEntity);
            $labelField = $target->layout->listFields[0] ?? 'id';

            try {
                $rows = $this->dataAccess->list($field->enumSourceEntity, new QueryCriteria(limit: self::MAX_SOURCE_OPTIONS, orderBy: [$labelField => 'asc']), $actor)->rows;
            } catch (AccessException) {
                $rows = [];
            }

            return [
                [DependencyOperator::In, DependencyOperator::NotIn, DependencyOperator::Empty, DependencyOperator::NotEmpty],
                array_map(static fn (array $row): array => ['value' => (string) $row['id'], 'label' => RecordLabel::of($target, $row, (string) $row['id'])], $rows),
            ];
        }

        return [[DependencyOperator::Empty, DependencyOperator::NotEmpty], []];
    }
}
