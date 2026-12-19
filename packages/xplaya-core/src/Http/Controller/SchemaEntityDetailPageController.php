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
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Admin\SchemaSynchronizer;
use Xplaya\Core\Http\FormulaTargets;
use Xplaya\Core\Http\Labels;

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
 *
 * Pedido de Cristian, verbatim: "En la vista de administración de
 * Entidades en la tabla de campos, debe aparecer ordenada alfabéticamente
 * por el nombre del campo." `sortedFields()` ordena por el mismo texto
 * que la tabla ya muestra primero en su columna "Campo" - la ETIQUETA
 * resuelta (`Labels::field()`, lo que en "Agregar campo" se llama
 * justamente "Nombre del campo", no `logicalName`, que ese formulario
 * llama "Nombre lógico") - nunca el orden de creación que traía
 * `$meta->fields` (el mismo que ve `SchemaGateway::findReadyFields()`).
 * `EntityMeta::$fields` es `readonly`, así que se ordena una COPIA - el
 * resto del motor (`typeChangeableFieldNames` más abajo, cualquier otro
 * consumidor de `$meta`) sigue viendo el orden original sin verse
 * afectado por este cambio, puramente de presentación en esta pantalla.
 */
#[AsController]
final class SchemaEntityDetailPageController
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly SchemaSynchronizer $synchronizer,
        private readonly Environment $twig,
        private readonly Labels $labels,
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
            'formulaTargets' => FormulaTargets::of($meta->formula),
            'fields' => $this->sortedFields($meta->name, $meta->fields),
            'managed' => $managed,
            'isCustomizable' => $this->synchronizer->isCustomizable($entity),
            // (B039) El toggle de "editable por defecto" en la plantilla
            // solo tiene sentido para una entidad managed que NO sea de
            // código - para una de código, EntityDefinition::
            // editableByDefault() en la clase decide, y esta fila de
            // entity_definition (si existe, por personalización) no tiene
            // ningún efecto sobre el EntityMeta real (ver el docblock de
            // SchemaSynchronizer::setEditableByDefault()). Mismo criterio
            // que 'deletable' ya usa un poco más abajo.
            'isCodeDefined' => $this->synchronizer->isCodeDefined($entity),
            'editableByDefault' => $this->synchronizer->isEditableByDefault($entity),
            // Borrar la entidad entera solo tiene sentido para una
            // creada de una con createEntity() - nunca para una de
            // EntityRegistry, aunque tenga personalización habilitada.
            'deletable' => $managed && !$this->synchronizer->isSystemEntity($entity),
            'managedFieldNames' => $managedFieldNames,
            'typeChangeableFieldNames' => $typeChangeableFieldNames,
            'error' => null,
        ]));
    }

    /**
     * @param array<int, FieldDefinition> $fields
     * @return array<int, FieldDefinition>
     */
    private function sortedFields(string $entityType, array $fields): array
    {
        $sorted = $fields;

        usort(
            $sorted,
            fn (FieldDefinition $a, FieldDefinition $b): int => self::sortKey($this->labels->field($entityType, $a->logicalName))
                <=> self::sortKey($this->labels->field($entityType, $b->logicalName)),
        );

        return $sorted;
    }

    /**
     * Minúsculas + tildes/diéresis/eñe llevadas a su letra base, para que
     * "alfabéticamente" no dependa de dónde caen los bytes UTF-8 de una
     * vocal acentuada (con strcmp/usort simple, una á cae DESPUÉS de la
     * z, no junto a la a) - sin depender de la extensión intl
     * (Collator/Normalizer), que este proyecto no declara como
     * requisito. Mismo criterio de "sin importar tildes/mayúsculas" que
     * ya usa el filtro en vivo del editor de layout de detalle
     * (`normalize()` en `app.js`), pero en PHP y sin `Intl.Collator` ni
     * `String.prototype.normalize()`.
     */
    private static function sortKey(string $label): string
    {
        $withoutAccents = strtr($label, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
        ]);

        return strtolower($withoutAccents);
    }
}
