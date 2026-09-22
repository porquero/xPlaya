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
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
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
     * (texto corto, teléfono, correo, web), después los tipos numéricos, y
     * el resto ("entre otros") al final - no el orden de declaración de
     * FieldType::cases().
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
        'url' => ['type' => FieldType::String, 'format' => FieldFormat::Url, 'label' => 'Web'],
        'int' => ['type' => FieldType::Int, 'format' => null, 'label' => 'Número entero'],
        'decimal' => ['type' => FieldType::Decimal, 'format' => null, 'label' => 'Decimal'],
        'text' => ['type' => FieldType::Text, 'format' => null, 'label' => 'Texto largo'],
        'bool' => ['type' => FieldType::Bool, 'format' => null, 'label' => 'Sí / No'],
        'datetime' => ['type' => FieldType::DateTime, 'format' => null, 'label' => 'Fecha y hora'],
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
                'values' => ['label' => '', 'labelPlural' => '', 'field' => '', 'column' => '', 'type' => '', 'required' => false, 'requiredDefault' => '', 'personalData' => false],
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
                'values' => ['label' => '', 'labelPlural' => '', 'field' => '', 'column' => '', 'type' => '', 'required' => false, 'requiredDefault' => '', 'personalData' => false],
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
            'required' => $request->request->has('required'),
            'requiredDefault' => (string) $request->request->get('requiredDefault', ''),
            'personalData' => $request->request->has('personalData'),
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
                );

                $this->synchronizer->setFieldRequired(
                    $entity,
                    $values['field'],
                    $values['required'],
                    $values['requiredDefault'] === '' ? null : $values['requiredDefault'],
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
        foreach (self::UI_TYPES as $value => $uiType) {
            $options[] = ['value' => $value, 'label' => $uiType['label']];
        }

        return $options;
    }
}
