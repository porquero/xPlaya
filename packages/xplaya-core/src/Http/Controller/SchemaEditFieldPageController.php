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
use Xplaya\Core\Access\Meta\BoolIcon;
use Xplaya\Core\Access\Meta\Autonumber;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Admin\SchemaSynchronizer;
use Xplaya\Core\Http\FormulaTargets;

/**
 * GET/POST /admin/schema/entities/{entity}/fields/{field}/edit -
 * lo único que un administrador puede seguir cambiando de un campo ya
 * creado (regla 11: nombre lógico y tipo, congelados para siempre): valor
 * por defecto (DDL), dato personal, y "Requerido" con su valor
 * de respaldo.
 *
 * Este formulario ya NO ofrece tocar la nulabilidad
 * (NOT NULL) - `SchemaSynchronizer::editField()` sigue recibiendo
 * `relaxToNullable`/`requireNotNull`, pero este controlador los deja
 * siempre en `false`: esa capacidad queda en el motor, dormida,
 * para quien la llame directo, y nunca dispara el backfill de filas NULL
 * desde acá. "Requerido" es la regla de negocio que la reemplaza en la
 * UI - separada de la base de datos, la hace cumplir `RowMapper::
 * toColumns()`, y `SchemaSynchronizer::setFieldRequired()` es quien la
 * persiste, sin DDL de por medio.
 *
 * Un campo deprecated no se puede editar - se muestra la página igual,
 * sin formulario, con el mismo criterio que SchemaAddFieldPageController
 * usa para una entidad sin personalización habilitada.
 */
#[AsController]
final class SchemaEditFieldPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/fields/{field}/edit', name: 'xplaya_admin_schema_field_edit', methods: ['GET', 'POST'])]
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

        $isAutonumber = $this->entities->get($entity)->fieldByLogicalName($field)?->format === FieldFormat::Autonumber;

        if ($current['deprecated']) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_edit.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'values' => $this->valuesFromCurrent($current),
                'autonumber' => false,
                'error' => null,
                'deprecated' => true,
                'formulaTargets' => FormulaTargets::of($this->entities->get($entity)->formula),
            ]), 422);
        }

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_edit.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'values' => $this->valuesFromCurrent($current) + ($isAutonumber ? $this->autonumberValues($entity, $field) : []),
                'autonumber' => $isAutonumber,
                'error' => null,
                'deprecated' => false,
                'formulaTargets' => FormulaTargets::of($this->entities->get($entity)->formula),
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_field_edit', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $values = [
            'default' => (string) $request->request->get('default', ''),
            'personalData' => $request->request->has('personalData'),
            'required' => $request->request->has('required'),
            'requiredDefault' => (string) $request->request->get('requiredDefault', ''),
            'helpText' => trim((string) $request->request->get('helpText', '')),
            'defaultExpression' => trim((string) $request->request->get('defaultExpression', '')),
            'readOnly' => $request->request->has('readOnly'),
            'boolIcon' => (string) $request->request->get('boolIcon', ''),
            'validationPattern' => trim((string) $request->request->get('validationPattern', '')),
            'matrixColumns' => (string) $request->request->get('matrixColumns', ''),
            'autonumberPrefix' => trim((string) $request->request->get('autonumberPrefix', '')),
            'autonumberPad' => (string) $request->request->get('autonumberPad', ''),
            'autonumberNext' => (string) $request->request->get('autonumberNext', ''),
        ];

        try {
            // relaxToNullable/requireNotNull siempre en false: este
            // formulario ya no ofrece tocar NOT NULL - solo
            // "Valor por defecto" (DDL, sigue existiendo tal cual estaba) y
            // "Dato personal" pasan por editField() ahora.
            $this->synchronizer->editField(
                $entity,
                $field,
                $values['default'] === '' ? null : $values['default'],
                $values['personalData'],
                relaxToNullable: false,
                requireNotNull: false,
                helpText: $values['helpText'] === '' ? null : $values['helpText'],
            );

            $this->synchronizer->setFieldRequired(
                $entity,
                $field,
                $values['required'],
                $values['requiredDefault'] === '' ? null : $values['requiredDefault'],
            );

            $this->synchronizer->setFieldDefaultExpression(
                $entity,
                $field,
                $values['defaultExpression'] === '' ? null : $values['defaultExpression'],
            );

            $this->synchronizer->setFieldReadOnly($entity, $field, $values['readOnly']);

            if ($current['type'] === 'bool') {
                $this->synchronizer->setFieldBoolIcon($entity, $field, BoolIcon::tryFrom($values['boolIcon']));
            }

            if ($current['type'] === 'matrix') {
                $this->synchronizer->setMatrixColumns(
                    $entity,
                    $field,
                    $current['matrixActions'] && trim($values['matrixColumns']) === '' ? [] : MatrixColumn::parseLines($values['matrixColumns']),
                );
            }

            if ($isAutonumber) {
                $this->synchronizer->setAutonumber(
                    $entity,
                    $field,
                    $values['autonumberPrefix'],
                    $values['autonumberPad'] === '' ? Autonumber::DEFAULT_PAD_LENGTH : (int) $values['autonumberPad'],
                    $values['autonumberNext'] === '' ? 1 : (int) $values['autonumberNext'],
                );
            } elseif (in_array($current['type'], ['string', 'text'], true)) {
                $this->synchronizer->setFieldValidationPattern(
                    $entity,
                    $field,
                    $values['validationPattern'] === '' ? null : $values['validationPattern'],
                );
            }

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
        } catch (\LogicException|\InvalidArgumentException $e) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_edit.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'values' => $values,
                'autonumber' => $isAutonumber,
                'error' => $e->getMessage(),
                'deprecated' => false,
                'formulaTargets' => FormulaTargets::of($this->entities->get($entity)->formula),
            ]));
        }
    }

    /** @return array{autonumberPrefix: string, autonumberPad: string, autonumberNext: string} */
    private function autonumberValues(string $entity, string $field): array
    {
        $settings = $this->synchronizer->autonumberSettings($entity, $field);

        return [
            'autonumberPrefix' => $settings['prefix'],
            'autonumberPad' => (string) $settings['padLength'],
            'autonumberNext' => (string) $settings['nextNumber'],
        ];
    }

    /**
     * Arranca reflejando el estado actual del campo - dejar todo tal cual y
     * guardar es un no-op, nunca un cambio accidental (mismo criterio que
     * ya regía para 'notNull' antes de que "Requerido" lo reemplazara).
     *
     * @param array{defaultValue: ?string, isPersonalData: bool, required: bool, requiredDefault: ?string, helpText: ?string, defaultExpression: ?string, ...} $current
     * @return array{matrixColumns: string, default: string, personalData: bool, required: bool, requiredDefault: string, helpText: string, defaultExpression: string, readOnly: bool, boolIcon: string, validationPattern: string}
     */
    private function valuesFromCurrent(array $current): array
    {
        return [
            'default' => (string) $current['defaultValue'],
            'personalData' => $current['isPersonalData'],
            'required' => $current['required'],
            'requiredDefault' => (string) ($current['requiredDefault'] ?? ''),
            'helpText' => (string) ($current['helpText'] ?? ''),
            'defaultExpression' => (string) ($current['defaultExpression'] ?? ''),
            'readOnly' => (bool) ($current['readOnly'] ?? false),
            'boolIcon' => (string) ($current['boolIcon'] ?? ''),
            'validationPattern' => (string) ($current['validationPattern'] ?? ''),
            'matrixColumns' => MatrixColumn::toLines(array_values(array_filter(
                $current['matrixColumns'] ?? [],
                static fn (MatrixColumn $c): bool => !($current['matrixActions'] ?? false) || !in_array($c->name, [MatrixColumn::ACTION_CODE, MatrixColumn::ACTION_LABEL, MatrixColumn::ACTION_SELECTED], true),
            ))),
        ];
    }
}
