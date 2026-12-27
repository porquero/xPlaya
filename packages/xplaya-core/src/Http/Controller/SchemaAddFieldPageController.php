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
use Xplaya\Core\Access\Meta\DatePrecision;
use Xplaya\Core\Access\Meta\Autonumber;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\LinkTemplate;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET/POST /admin/schema/entities/{entity}/fields/new - el equivalente web
 * de xplaya:schema:add-field, sobre el mismo
 * SchemaSynchronizer::addField() que el comando de consola. La lista de
 * tipos ofrecidos es el mismo filtro que ya hace AddFieldCommand
 * (FieldType::Id siempre sintetizado, FieldType::Enum sin catálogo de
 * valores todavía) para no ofrecer en el formulario algo que
 * el propio SchemaSynchronizer va a rechazar de todas formas.
 */
#[AsController]
final class SchemaAddFieldPageController
{
    /**
     * Un único selector "Tipo" para el administrador, aunque por debajo
     * sigan siendo dos conceptos ortogonales (FieldType + FieldFormat, ver
     * Access\Meta\FieldFormat). Antes de esto había dos `<select>`
     * separados ("Tipo" + "Formato esperado", visible solo para
     * "Texto corto") - Cristian pidió fundirlos: un valor de tipo elegido
     * acá se traduce a (FieldType, ?FieldFormat) en decodeUiType(), sin
     * tocar ninguna otra capa del motor (SchemaSynchronizer::addField()
     * sigue recibiendo los mismos dos parámetros que siempre).
     *
     * Orden pedido por Cristian: los formatos de "Texto corto" primero
     * (texto corto, teléfono, correo, link), después los tipos numéricos, y
     * el resto ("entre otros") al final - no el orden de declaración de
     * FieldType::cases().
     *
     * B035: 'link' reemplaza a la vieja entrada 'url' ("Web") - sigue
     * siendo FieldFormat::Link (antes Url, ver su docblock), pero ahora
     * el formulario pide, además, una LinkTemplate (self::
     * LINK_TEMPLATE_LABELS) que decide cómo se arma el link clickeable.
     *
     * B036: 'currency' es un sentinel sin FieldType propio - no
     * corresponde a UN campo sino al bundle de tres que
     * SchemaSynchronizer::addCurrencyField() provisiona (ver su docblock).
     * Por eso 'type' es ?FieldType (null solo para esta entrada) en vez
     * del FieldType siempre-presente que valía hasta B036.
     *
     * @var array<string, array{type: ?FieldType, format: ?FieldFormat, label: string}>
     */
    private const UI_TYPES = [
        'string' => ['type' => FieldType::String, 'format' => null, 'label' => 'Texto corto'],
        'phone' => ['type' => FieldType::String, 'format' => FieldFormat::Phone, 'label' => 'Teléfono'],
        'email' => ['type' => FieldType::String, 'format' => FieldFormat::Email, 'label' => 'Correo electrónico'],
        'link' => ['type' => FieldType::String, 'format' => FieldFormat::Link, 'label' => 'Link'],
        'location' => ['type' => FieldType::String, 'format' => FieldFormat::Location, 'label' => 'Ubicación (latitud y longitud)'],
        'autonumber' => ['type' => FieldType::String, 'format' => FieldFormat::Autonumber, 'label' => 'Autonumérico (folio)'],
        'int' => ['type' => FieldType::Int, 'format' => null, 'label' => 'Número entero'],
        'decimal' => ['type' => FieldType::Decimal, 'format' => null, 'label' => 'Decimal'],
        'text' => ['type' => FieldType::Text, 'format' => null, 'label' => 'Texto largo'],
        'bool' => ['type' => FieldType::Bool, 'format' => null, 'label' => 'Sí / No'],
        'date' => ['type' => FieldType::Date, 'format' => null, 'label' => 'Fecha'],
        'datetime' => ['type' => FieldType::DateTime, 'format' => null, 'label' => 'Fecha y hora'],
        'time' => ['type' => FieldType::Time, 'format' => null, 'label' => 'Hora'],
        'matrix' => ['type' => FieldType::Matrix, 'format' => null, 'label' => 'Botones de acción'],
        'file' => ['type' => FieldType::File, 'format' => null, 'label' => 'Archivo'],
        'files' => ['type' => FieldType::Files, 'format' => null, 'label' => 'Archivos múltiples'],
        // B007: catálogo de valores. Se carga DESPUÉS de crear el campo,
        // desde "Valores" en el detalle de la entidad. Eso ya no le impide
        // ser "Requerido" con un valor de respaldo - ese respaldo es
        // metadata de negocio (setFieldRequired()), nunca un DEFAULT de
        // columna, así que no depende del catálogo.
        'enum' => ['type' => FieldType::Enum, 'format' => null, 'label' => 'Lista'],
        // B036: no es un FieldType nuevo - ver el docblock de UI_TYPES y
        // de SchemaSynchronizer::addCurrencyField(). 'Requerido'/'Datos
        // personales' del formulario (si se marcan) aplican solo al monto,
        // nunca al selector de moneda ni al calculado - ver el branch
        // dedicado en __invoke() de abajo.
        'currency' => ['type' => null, 'format' => null, 'label' => 'Moneda'],
    ];

    /**
     * B035: opciones del selector "Plantilla", visible (por JS) solo
     * cuando "Tipo" es 'link'. El valor de UI ES el value de LinkTemplate
     * - a diferencia de UI_TYPES, acá no hace falta traducir nada, así que
     * no existe un "LINK_TEMPLATE_UI" separado.
     *
     * @var array<string, string>
     */
    private const LINK_TEMPLATE_LABELS = [
        'mailto' => 'Correo electrónico (mailto:)',
        'tel' => 'Teléfono (tel:)',
        'url' => 'Web (https://)',
        'whatsapp' => 'WhatsApp (wa.me)',
    ];

    /**
     * B045: opciones del selector "Precisión", visible (por JS) solo
     * cuando "Tipo" es 'date' - mismo mecanismo que self::LINK_TEMPLATE_LABELS
     * para 'link'. El valor de UI ES el value de DatePrecision.
     *
     * @var array<string, string>
     */
    private const DATE_PRECISION_LABELS = [
        'full' => 'Fecha completa',
        'month' => 'Solo mes y año',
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
        // recién al enviar el formulario entero. null = nunca se habilitó;
        // false = se habilitó y después se deshabilitó
        // (SchemaSynchronizer::setCustomizable()) - dos mensajes
        // distintos porque la salida ("habilitala" vs. "rehabilitala") es
        // distinta.
        $customizable = $this->synchronizer->isCustomizable($entity);
        if ($customizable !== true) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_new.html.twig', [
                'entity' => $entity,
                'typeOptions' => [],
                'linkTemplateOptions' => [],
                'datePrecisionOptions' => [],
                'values' => ['label' => '', 'labelPlural' => '', 'field' => '', 'column' => '', 'type' => '', 'linkTemplate' => '', 'validationPattern' => '', 'helpText' => '', 'datePrecision' => '', 'boolIcon' => '', 'required' => false, 'requiredDefault' => '', 'personalData' => false, 'readOnly' => false],
                'error' => null,
                'unmanaged' => $customizable === null,
                'disabled' => $customizable === false,
            ]), 422);
        }

        $typeOptions = $this->typeOptions();
        $linkTemplateOptions = $this->linkTemplateOptions();
        $datePrecisionOptions = $this->datePrecisionOptions();

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_new.html.twig', [
                'entity' => $entity,
                'typeOptions' => $typeOptions,
                'linkTemplateOptions' => $linkTemplateOptions,
                'datePrecisionOptions' => $datePrecisionOptions,
                'values' => ['label' => '', 'labelPlural' => '', 'field' => '', 'column' => '', 'type' => '', 'linkTemplate' => '', 'validationPattern' => '', 'helpText' => '', 'datePrecision' => '', 'boolIcon' => '', 'required' => false, 'requiredDefault' => '', 'personalData' => false, 'readOnly' => false],
                'error' => null,
                'unmanaged' => false,
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_add_field', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $values = [
            'label' => trim((string) $request->request->get('label', '')),
            'labelPlural' => trim((string) $request->request->get('labelPlural', '')),
            'field' => trim((string) $request->request->get('field', '')),
            'column' => trim((string) $request->request->get('column', '')),
            'type' => (string) $request->request->get('type', ''),
            'linkTemplate' => (string) $request->request->get('linkTemplate', ''),
            'validationPattern' => trim((string) $request->request->get('validationPattern', '')),
            'helpText' => trim((string) $request->request->get('helpText', '')),
            'boolIcon' => (string) $request->request->get('boolIcon', ''),
            'datePrecision' => (string) $request->request->get('datePrecision', ''),
            'autonumberPrefix' => trim((string) $request->request->get('autonumberPrefix', '')),
            'autonumberPad' => (string) $request->request->get('autonumberPad', ''),
            'autonumberNext' => (string) $request->request->get('autonumberNext', ''),
            'required' => $request->request->has('required'),
            'requiredDefault' => (string) $request->request->get('requiredDefault', ''),
            'personalData' => $request->request->has('personalData'),
            'readOnly' => $request->request->has('readOnly'),
            'matrixColumns' => (string) $request->request->get('matrixColumns', ''),
            'matrixActions' => ($request->request->get('type') === 'matrix'),
        ];

        // Un único valor de "Tipo" ($values['type']) se descompone acá en
        // los dos parámetros que SchemaSynchronizer::addField() siempre
        // esperó (FieldType + ?FieldFormat) - ver el docblock de
        // self::UI_TYPES. Un valor fuera del mapa (manipulado a mano, o un
        // tipo que UI_TYPES deliberadamente no lista, como Id/Enum) se
        // rechaza acá mismo, antes de llegar al motor.
        $uiType = self::UI_TYPES[$values['type']] ?? null;
        $error = null;

        if ($uiType === null) {
            $error = sprintf('Tipo de campo desconocido o no soportado: "%s".', $values['type']);
        }

        // B035: mismo criterio que $uiType - un valor de plantilla fuera
        // de LinkTemplate se decodifica a null acá y SchemaSynchronizer::
        // addField() es quien lo rechaza (ya necesita esa validación para
        // cualquier otro llamador directo, no solo esta pantalla). Solo
        // tiene sentido decodificarlo cuando el tipo elegido es 'link' -
        // para cualquier otro tipo addField() lo rechaza igual, porque
        // $format no va a ser FieldFormat::Link.
        $linkTemplate = $values['type'] === 'link' ? LinkTemplate::tryFrom($values['linkTemplate']) : null;
        $validationPattern = $values['validationPattern'] === '' ? null : $values['validationPattern'];
        $helpText = $values['helpText'] === '' ? null : $values['helpText'];

        // B045: mismo criterio que $linkTemplate arriba - solo tiene
        // sentido decodificarlo cuando el tipo elegido es 'date'. Un valor
        // vacio o desconocido decodifica a null - SchemaSynchronizer::
        // addField() lo completa solo con DatePrecision::Full en ese caso,
        // a diferencia de $linkTemplate, que addField() SI rechaza vacio.
        $datePrecision = $values['type'] === 'date' ? DatePrecision::tryFrom($values['datePrecision']) : null;

        $matrixColumns = [];
        if ($error === null && $values['type'] === 'matrix') {
            try {
                // Con botones de acción las columnas base ya vienen incluidas: las extra son opcionales.
                $matrixColumns = $values['matrixActions'] && trim($values['matrixColumns']) === '' ? [] : MatrixColumn::parseLines($values['matrixColumns']);
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        if ($error === null) {
            try {
                if ($values['type'] === 'currency') {
                    // B036: un único campo lógico/columna en el formulario
                    // (el mismo par $values['field']/$values['column'] de
                    // siempre) nombra el MONTO - los otros dos campos del
                    // bundle ({field}MonedaId, {field}Convertido) los
                    // deriva addCurrencyField() por su cuenta (ver su
                    // docblock). "Requerido"/"Datos personales" aplican
                    // solo al monto, nunca al selector de moneda ni al
                    // calculado.
                    $this->synchronizer->addCurrencyField(
                        $entity,
                        $values['field'],
                        $values['column'],
                        label: $values['label'] === '' ? null : $values['label'],
                        labelPlural: $values['labelPlural'] === '' ? null : $values['labelPlural'],
                        required: $values['required'],
                        requiredDefault: $values['requiredDefault'] === '' ? null : $values['requiredDefault'],
                        isPersonalData: $values['personalData'],
                        helpText: $helpText,
                    );

                    return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
                }

                // Un campo nuevo nace siempre anulable a nivel de base de
                // datos - "Requerido" (setFieldRequired() abajo) es quien
                // decide, como regla de NEGOCIO y sin tocar el DDL, si hace
                // falta un valor. El viejo par nullable/defaultValue ligado
                // a NOT NULL sigue existiendo en el motor para quien lo
                // llame directo, pero ya no se ofrece desde esta pantalla.
                $this->synchronizer->addField(
                    $entity,
                    $values['field'],
                    $values['column'],
                    $uiType['type'],
                    nullable: true,
                    defaultValue: null,
                    isPersonalData: $values['personalData'],
                    format: $uiType['format'],
                    label: $values['label'] === '' ? null : $values['label'],
                    labelPlural: $values['labelPlural'] === '' ? null : $values['labelPlural'],
                    linkTemplate: $linkTemplate,
                    validationPattern: $validationPattern,
                    helpText: $helpText,
                    datePrecision: $datePrecision,
                    matrixColumns: $matrixColumns,
                    matrixActions: $values['type'] === 'matrix' && $values['matrixActions'],
                );

                $this->synchronizer->setFieldRequired(
                    $entity,
                    $values['field'],
                    $values['required'],
                    $values['requiredDefault'] === '' ? null : $values['requiredDefault'],
                );

                if ($values['type'] === 'bool' && $values['boolIcon'] !== '') {
                    $this->synchronizer->setFieldBoolIcon($entity, $values['field'], BoolIcon::tryFrom($values['boolIcon']));
                }

                if ($values['readOnly']) {
                    $this->synchronizer->setFieldReadOnly($entity, $values['field'], true);
                }

                if ($values['type'] === 'autonumber') {
                    $this->synchronizer->setAutonumber(
                        $entity,
                        $values['field'],
                        $values['autonumberPrefix'],
                        $values['autonumberPad'] === '' ? Autonumber::DEFAULT_PAD_LENGTH : (int) $values['autonumberPad'],
                        $values['autonumberNext'] === '' ? 1 : (int) $values['autonumberNext'],
                    );
                }

                return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
            } catch (\LogicException|\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/field_new.html.twig', [
            'entity' => $entity,
            'typeOptions' => $typeOptions,
            'linkTemplateOptions' => $linkTemplateOptions,
            'datePrecisionOptions' => $datePrecisionOptions,
            'values' => $values,
            'error' => $error,
        ]));
    }

    /** @return array<int, array{value: string, label: string}> */
    private function typeOptions(): array
    {
        $options = [];
        foreach (self::UI_TYPES as $value => $uiType) {
            $options[] = ['value' => $value, 'label' => $uiType['label']];
        }

        return $options;
    }

    /** @return array<int, array{value: string, label: string}> */
    private function linkTemplateOptions(): array
    {
        $options = [];
        foreach (self::LINK_TEMPLATE_LABELS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /** @return array<int, array{value: string, label: string}> */
    private function datePrecisionOptions(): array
    {
        $options = [];
        foreach (self::DATE_PRECISION_LABELS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }
}
