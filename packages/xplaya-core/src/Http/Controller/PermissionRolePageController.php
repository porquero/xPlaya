<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\Permission\AccessLevel;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Admin\PermissionAdministrator;

/**
 * GET /admin/permissions/roles/{role} (B002) - la pantalla
 * principal de un rol: la matriz entidad x acción x alcance
 * y los 8 permisos globales, cada una su propio <form> y su
 * propio controlador de guardado (PermissionMatrixSaveController/
 * PermissionGlobalSaveController) - dos POSTs independientes a la misma
 * página GET, nunca un solo formulario gigante. Las excepciones de campo
 * viven en una página aparte por entidad
 * (PermissionFieldExceptionsPageController) - meterlas acá haría que la
 * página creciera con cada campo de cada entidad del sistema.
 *
 * `entity_type()`/`GLOBAL_PERMISSION_LABELS` etc. son texto fijo en
 * español, no `label()` - las pantallas de administración de
 * esquema tampoco lo usan todavía (B009 del backlog), y esta sigue el
 * mismo criterio para no adelantarse a esa ronda.
 */
#[AsController]
final class PermissionRolePageController
{
    public const ACTION_LABELS = [
        'create' => 'Crear',
        'read' => 'Leer',
        'edit' => 'Editar',
        'delete' => 'Borrar',
    ];

    public const ACCESS_LEVEL_LABELS = [
        'no' => 'No',
        'own' => 'Propios',
        'team' => 'Equipo',
        'all' => 'Todos',
    ];

    public const GLOBAL_PERMISSION_LABELS = [
        'assignment' => 'Asignación de registros a otros usuarios',
        'user' => 'Ver actividad de otros usuarios',
        'dataPrivacy' => 'Ver/anonimizar datos personales',
        'export' => 'Exportar registros',
        'import' => 'Importar registros desde un archivo CSV',
        'print' => 'Imprimir registros (PDF)',
        'helpManage' => 'Administrar la ayuda contextual',
        'lockRecord' => 'Bloquear y desbloquear registros',
        'printTemplateManage' => 'Administrar plantillas de impresión',
        'automationManage' => 'Administrar Automations',
        'connectorManage' => 'Administrar conectores con sistemas externos',
        'menuManage' => 'Administrar el menú de navegación',
        'actionAnswer' => 'Responder botones de acción antiguos (los nuevos se configuran en la regla que los ofrece)',
        'massUpdate' => 'Actualización masiva',
        'groupEmailAccount' => 'Cuentas de correo grupales',
        'followerManagement' => 'Gestión de seguidores',
        'message' => 'Mensajería interna',
    ];

    public const GLOBAL_PERMISSION_VALUE_LABELS = [
        'no' => 'No',
        'team' => 'Equipo',
        'all' => 'Todos',
        'yes' => 'Sí',
    ];

    public function __construct(
        private readonly PermissionAdministrator $permissions,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/permissions/roles/{role}', name: 'xplaya_admin_permissions_role', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $role): Response
    {
        try {
            $roleRow = $this->permissions->findRole($role);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        $currentGlobals = $this->permissions->globalPermissions($role);

        $globalRows = [];
        foreach (GlobalPermission::cases() as $permission) {
            // Only the permissions some function consults are offered.
            if (!$permission->isEnforced()) {
                continue;
            }

            $globalRows[] = [
                'permission' => $permission,
                'label' => self::GLOBAL_PERMISSION_LABELS[$permission->value],
                'enforced' => $permission->isEnforced(),
                'allowedValues' => $permission->allowedValues(),
                'currentValue' => $currentGlobals[$permission->value] ?? null,
            ];
        }

        return new Response($this->twig->render('@XplayaCore/admin/permissions/role.html.twig', [
            'role' => $roleRow,
            'matrix' => $this->permissions->entityPermissionMatrix($role),
            'actions' => Action::cases(),
            'accessLevels' => AccessLevel::cases(),
            'actionLabels' => self::ACTION_LABELS,
            'accessLevelLabels' => self::ACCESS_LEVEL_LABELS,
            'globalRows' => $globalRows,
            'globalValueLabels' => self::GLOBAL_PERMISSION_VALUE_LABELS,
        ]));
    }
}
