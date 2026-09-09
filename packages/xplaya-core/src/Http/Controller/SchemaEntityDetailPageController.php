<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET /admin/schema/entities/{entity} - todos los campos de una entidad,
 * incluidos los que el CRUD de registros nunca muestra:
 * System (id, timestamps), Internal (User.passwordHash, User.isAdmin)
 * y Deprecated (cambio de tipo - fuera de alcance
 * de esta ronda, pero ya pueden existir campos así en datos reales). Este
 * es precisamente el lugar donde eso debe ser visible: un administrador
 * necesita ver el esquema completo, no la vista recortada que ve
 * DataAccess al servir un registro.
 *
 * `managed` (SchemaSynchronizer::isManaged()) le dice a la plantilla si
 * "Agregar campo" va a funcionar - Account/Contact/Task/User/Team/Role son
 * EntityRegistry (código), nunca tuvieron fila en
 * xplaya_entity_definition, así que SchemaSynchronizer los rechaza. Mejor
 * avisarlo acá que dejar que se entere recién al enviar el
 * formulario de agregar campo.
 */
#[AsController]
final class SchemaEntityDetailPageController
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly SchemaSynchronizer $synchronizer,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}', name: 'xplaya_admin_schema_entity_detail', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $managed = $this->synchronizer->isManaged($entity);
        $meta = $this->entities->get($entity);
        $managedFieldNames = $this->synchronizer->managedFieldNames($entity);

        // B008: solo tiene sentido ofrecer "Cambiar tipo" sobre un
        // campo que field_definition gobierna (mismo universo que
        // managedFieldNames ya recorta para Editar/Borrar) Y cuyo tipo
        // actual tiene al menos una conversión soportada
        // (SchemaSynchronizer::allowedTypeTransitions()) - lo contrario es
        // ofrecer un botón que changeFieldType() va a rechazar siempre.
        $typeChangeableFieldNames = [];
        foreach ($meta->fields as $field) {
            if (in_array($field->logicalName, $managedFieldNames, true)
                && $this->synchronizer->allowedTypeTransitions($field->type) !== []
            ) {
                $typeChangeableFieldNames[] = $field->logicalName;
            }
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/entity_detail.html.twig', [
            'meta' => $meta,
            'managed' => $managed,
            'isCustomizable' => $this->synchronizer->isCustomizable($entity),
            // Borrar la entidad entera solo tiene sentido para una
            // creada de una con createEntity() - nunca para una de
            // EntityRegistry, aunque tenga personalización habilitada.
            'deletable' => $managed && !$this->synchronizer->isCodeDefined($entity),
            'managedFieldNames' => $managedFieldNames,
            'typeChangeableFieldNames' => $typeChangeableFieldNames,
            'error' => null,
        ]));
    }
}
