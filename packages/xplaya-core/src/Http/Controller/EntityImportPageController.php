<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Import\CsvImporter;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET/POST /entities/{type}/import - loads records from a CSV file (global
 * permission `import`). The work is CsvImporter's, through DataAccess as the
 * person importing, so every row meets the same permissions and validation as
 * a record typed by hand. The page shows what was created, updated and
 * rejected, with the spreadsheet row of each rejection.
 */
#[AsController]
final class EntityImportPageController
{
    public function __construct(
        private readonly CsvImporter $importer,
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly GlobalPermissionResolver $globalPermissions,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly Labels $labels,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/entities/{type}/import', name: 'xplaya_entity_import', methods: ['GET', 'POST'], priority: 10)]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, Request $request): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $meta = $this->entities->get($type);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        if (!$this->globalPermissions->grants($actor, GlobalPermission::Import)) {
            throw new AccessDeniedException('No tiene permiso para importar registros.');
        }

        $fillable = array_values(array_filter(
            $this->dataAccess->creatableFieldNames($type, $actor),
            static fn (string $name): bool => !in_array($meta->fieldByLogicalName($name)?->type, [FieldType::File, FieldType::Files, FieldType::Matrix], true),
        ));
        if ($fillable === []) {
            throw new AccessDeniedException('No tiene permiso para crear registros de esta entidad.');
        }

        $options = [];
        foreach ($fillable as $name) {
            $options[] = ['name' => $name, 'label' => $this->labels->field($type, $name)];
        }
        usort($options, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        $view = ['type' => $type, 'fields' => $options, 'error' => null, 'report' => null, 'keyField' => '', 'maxRows' => CsvImporter::MAX_ROWS];

        if ($request->isMethod('POST')) {
            $view = $this->process($request, $view, $meta, $fillable, $actor, $type);
        }

        return new Response($this->twig->render('@XplayaCore/entity/import.html.twig', $view));
    }

    /**
     * @param array<string, mixed> $view
     * @param list<string> $fillable
     * @return array<string, mixed>
     */
    private function process(Request $request, array $view, \Xplaya\Core\Access\Meta\EntityMeta $meta, array $fillable, \Xplaya\Core\Access\UserContext $actor, string $type): array
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_import', (string) $request->request->get('_csrf_token')))) {
            $view['error'] = 'La sesión expiró. Vuelve a intentarlo.';

            return $view;
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            $view['error'] = 'Elige un archivo CSV para importar.';

            return $view;
        }

        $keyField = trim((string) $request->request->get('keyField', ''));
        $view['keyField'] = $keyField;
        if ($keyField !== '' && !in_array($keyField, $fillable, true)) {
            $view['error'] = 'El campo que identifica el registro no es válido.';

            return $view;
        }

        try {
            $parsed = CsvImporter::parse((string) file_get_contents($file->getPathname()));
        } catch (\InvalidArgumentException $e) {
            $view['error'] = $e->getMessage();

            return $view;
        }

        $mapping = CsvImporter::mapColumns($parsed['headers'], $fillable, fn (string $name): string => $this->labels->field($type, $name));
        if ($mapping['map'] === []) {
            $view['error'] = 'Ningún encabezado del archivo coincide con un campo. Descarga la plantilla para ver los nombres esperados.';
            $view['ignored'] = $mapping['ignored'];

            return $view;
        }

        $view['report'] = $this->importer->run($meta, $parsed['rows'], $mapping['map'], $mapping['ignored'], $keyField === '' ? null : $keyField, $actor, fn (string $name): string => $this->labels->field($type, $name));
        $view['rowsRead'] = count($parsed['rows']);

        return $view;
    }
}
