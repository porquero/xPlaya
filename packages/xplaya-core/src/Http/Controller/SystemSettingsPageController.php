<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\DateDisplayFormat;
use Xplaya\Core\Access\Meta\TimeDisplayFormat;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemRequirements;
use Xplaya\Core\Admin\SystemSettingsAdministrator;
use Xplaya\Core\Http\AiCatalog;
use Xplaya\Core\Http\RecordLabel;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET/POST /admin/settings - "Configuración general" (B036): hoy solo la
 * moneda base, el primer valor GLOBAL del sistema. Cristian mencionó
 * varios más para el futuro (idioma, decimales, formato de moneda, zona
 * horaria, separadores, formato de fecha) - cada uno suma su propia fila
 * de formulario acá y su propio find/save en SystemSettingsAdministrator/
 * SystemSettingGatewayInterface cuando se implemente, nunca un mecanismo
 * genérico.
 *
 * Un solo controlador GET+POST, form plano + redirect a sí mismo - mismo
 * criterio que SchemaFieldEnumValuesPageController/
 * SchemaEntityLayoutListPageController: no hay nada tan rico que perder
 * entre POSTs como para justificar JSON/fetch.
 *
 * El desplegable de monedas usa el MISMO patrón que
 * EntityCreatePageController::enumSourceOptions() (B034): hasta 200
 * registros de Moneda, ordenados por su propio primer campo de listado
 * (que es también la etiqueta de cada opción) - un actor sin Read sobre
 * Moneda ve el desplegable vacío en vez de que la pantalla explote. Para
 * cargar/editar monedas en sí, este controlador no ofrece nada propio a
 * propósito: el link "Administrar monedas" de la plantilla manda a
 * /entities/Moneda, el CRUD genérico del Entity Manager - "usar el manejo
 * de entidades para añadir monedas", tal cual lo pidió Cristian.
 *
 * B045: segundo y tercer valor global, "Formato de fecha"/"Formato de
 * hora" (Access\Meta\DateDisplayFormat/TimeDisplayFormat) - mismo <select>
 * simple que "Moneda base", sin ningún I/O propio (los dos enums son
 * cerrados, sus opciones salen de ::cases()). A diferencia de la moneda
 * base, nunca llegan null a la plantilla: Admin\SystemSettingsAdministrator::
 * getDateFormat()/getTimeFormat() ya resuelven un default (Ymd/H24) antes
 * de que este controlador los toque.
 */
#[AsController]
final class SystemSettingsPageController
{
    public function __construct(
        private readonly SystemSettingsAdministrator $settings,
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly SystemRequirements $requirements,
    ) {
    }

    #[Route(path: '/admin/settings', name: 'xplaya_admin_settings', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request): Response
    {
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/settings/index.html.twig', [
                'baseCurrencyId' => $this->settings->getBaseCurrencyId(),
                'currencies' => $this->currencyOptions($actor),
                'dateFormat' => $this->settings->getDateFormat(),
                'dateFormatOptions' => DateDisplayFormat::cases(),
                'timeFormat' => $this->settings->getTimeFormat(),
                'timeFormatOptions' => TimeDisplayFormat::cases(),
                'timeZone' => $this->settings->getTimeZone(),
                'timeZoneGroups' => $this->timeZoneGroups(),
                'aiProvider' => $this->settings->provider(),
                'aiModel' => $this->settings->model(),
                'aiHasKey' => $this->settings->hasAiApiKey(),
                'aiProviders' => SystemSettingsAdministrator::AI_PROVIDERS,
                'aiCatalog' => AiCatalog::PROVIDERS,
                'storage' => $this->settings->storageForm(),
                'requirements' => $this->requirementsView(),
                'error' => null,
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_settings', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $baseCurrencyId = $request->request->get('baseCurrencyId');
        $baseCurrencyId = is_string($baseCurrencyId) && $baseCurrencyId !== '' ? $baseCurrencyId : null;
        $dateFormat = (string) $request->request->get('dateFormat', '');
        $timeFormat = (string) $request->request->get('timeFormat', '');

        try {
            $this->settings->setBaseCurrencyId($baseCurrencyId);
            $this->settings->setDateFormat($dateFormat);
            $this->settings->setTimeFormat($timeFormat);
            // Cada tarjeta de la pantalla envía solo lo suyo más los demás
            // valores ocultos; una petición sin zona horaria no la toca.
            if ($request->request->has('timeZone')) {
                $this->settings->setTimeZone((string) $request->request->get('timeZone'));
            }

            if ($request->request->has('aiForm')) {
                $this->settings->setAiSettings(
                    (string) $request->request->get('aiProvider', ''),
                    AiCatalog::model($request, (string) $request->request->get('aiProvider', '')) ?? (string) $request->request->get('aiModel', ''),
                    (string) $request->request->get('aiApiKey', ''),
                    $request->request->getBoolean('aiClearKey'),
                );
            }

            if ($request->request->has('storageForm')) {
                $this->settings->setStorageSettings(
                    (string) $request->request->get('storageDriver', 'local'),
                    (string) $request->request->get('storageBucket', ''),
                    (string) $request->request->get('storageRegion', ''),
                    (string) $request->request->get('storageEndpoint', ''),
                    (string) $request->request->get('storageAccessKey', ''),
                    (string) $request->request->get('storageSecret', ''),
                    (string) $request->request->get('storagePrefix', ''),
                    (string) $request->request->get('storageMaxMb', ''),
                    (string) $request->request->get('storageExtensions', ''),
                    $request->request->getBoolean('storageClearSecret'),
                );
            }

            return new RedirectResponse($this->router->generate('xplaya_admin_settings'));
        } catch (\LogicException|\InvalidArgumentException $e) {
            return new Response($this->twig->render('@XplayaCore/admin/settings/index.html.twig', [
                'baseCurrencyId' => $baseCurrencyId,
                'currencies' => $this->currencyOptions($actor),
                'dateFormat' => $this->settings->getDateFormat(),
                'dateFormatOptions' => DateDisplayFormat::cases(),
                'timeFormat' => $this->settings->getTimeFormat(),
                'timeFormatOptions' => TimeDisplayFormat::cases(),
                'timeZone' => $this->settings->getTimeZone(),
                'timeZoneGroups' => $this->timeZoneGroups(),
                'aiProvider' => $this->settings->provider(),
                'aiModel' => $this->settings->model(),
                'aiHasKey' => $this->settings->hasAiApiKey(),
                'aiProviders' => SystemSettingsAdministrator::AI_PROVIDERS,
                'aiCatalog' => AiCatalog::PROVIDERS,
                'storage' => $this->settings->storageForm(),
                'requirements' => $this->requirementsView(),
                'error' => $e->getMessage(),
            ]));
        }
    }

    /**
     * Revisión de requisitos del servidor para la tarjeta "Requisitos del
     * sistema": cada revisión más cuántas hay de cada estado.
     *
     * @return array{checks: array<int, array<string, string>>, summary: array{ok: int, warning: int, error: int}}
     */
    private function requirementsView(): array
    {
        $checks = $this->requirements->checks();

        return ['checks' => $checks, 'summary' => SystemRequirements::summary($checks)];
    }

    /**
     * Hasta 200 monedas (mismo límite que assignableUsers()/
     * enumSourceOptions(), B034 - pensado para un catálogo chico), value=id
     * / label=primer campo de listado de Moneda. Un actor sin Read sobre
     * Moneda, o sin ninguna moneda cargada todavía, deja el desplegable
     * vacío en vez de romper la pantalla.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function currencyOptions(UserContext $actor): array
    {
        if (!$this->entities->has('Moneda')) {
            return [];
        }

        $meta = $this->entities->get('Moneda');
        $labelField = $meta->layout->listFields[0] ?? 'id';

        try {
            $result = $this->dataAccess->list('Moneda', new QueryCriteria(limit: 200, orderBy: [$labelField => 'asc']), $actor);
        } catch (AccessException) {
            return [];
        }

        $options = array_map(
            static fn (array $row): array => ['value' => (string) $row['id'], 'label' => RecordLabel::of($meta, $row, (string) $row['id'])],
            $result->rows,
        );

        return $this->withBaseCurrencyFirst($options);
    }

    /**
     * B036 (ajuste, pedido de Cristian: "la lista para tipo de moneda
     * siempre debe iniciar con la moneda base del sistema") - mismo
     * mecanismo que EntityCreatePageController/EntityEditPageController
     * usan para el selector de moneda de un Campo tipo Moneda (copia
     * propia, mismo criterio de duplicación que ya rige entre esos dos:
     * ver el docblock de EntityEditPageController::enumSourceOptions()).
     * Acá, a diferencia de esos dos, $this->settings YA es
     * SystemSettingsAdministrator (inyectado desde el principio de esta
     * clase), así que no hace falta agregar ninguna dependencia nueva.
     *
     * @param array<int, array{value: string, label: string}> $options
     * @return array<int, array{value: string, label: string}>
     */
    private function withBaseCurrencyFirst(array $options): array
    {
        $baseCurrencyId = $this->settings->getBaseCurrencyId();
        if ($baseCurrencyId === null) {
            return $options;
        }

        $baseIndex = null;
        foreach ($options as $index => $option) {
            if ($option['value'] === $baseCurrencyId) {
                $baseIndex = $index;
                break;
            }
        }

        if ($baseIndex === null || $baseIndex === 0) {
            return $options;
        }

        $base = $options[$baseIndex];
        unset($options[$baseIndex]);

        return array_merge([$base], array_values($options));
    }

    /**
     * Zonas horarias agrupadas por región ("America", "Europe", ...) para el
     * desplegable.
     *
     * @return array<string, array<int, string>>
     */
    private function timeZoneGroups(): array
    {
        $groups = [];
        foreach (\DateTimeZone::listIdentifiers() as $identifier) {
            $region = str_contains($identifier, '/') ? explode('/', $identifier, 2)[0] : 'Otras';
            $groups[$region][] = $identifier;
        }

        return $groups;
    }
}
