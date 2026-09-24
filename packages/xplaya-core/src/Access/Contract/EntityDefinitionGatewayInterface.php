<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Read-only access to `entity_definition` / `field_definition`
 * for whoever turns them into EntityMeta - Schema\DbEntityMetaProvider,
 * and nothing else. Lives in Access/Contract for the same reason
 * PermissionGatewayInterface does: Security and Infrastructure cannot
 * depend on each other under deptrac.yaml, so a contract either side needs
 * has to sit one layer up.
 *
 * Deliberately separate from SchemaGatewayInterface, which writes and runs
 * DDL - this one only ever reads rows that are already `is_ready = true`,
 * which is what lets DbEntityMetaProvider stay as simple as EntityRegistry
 * itself.
 */
interface EntityDefinitionGatewayInterface
{
    /**
     * @return array<int, array{
     *     id: string,
     *     name: string,
     *     tableName: string,
     *     supportsOwnScope: bool,
     *     supportsTeamScope: bool,
     *     editableByDefault: bool,
     * }>
     */
    public function findReadyEntities(): array;

    /**
     * @return array<int, array{
     *     logicalName: string,
     *     column: string,
     *     type: string,
     *     format: ?\Xplaya\Core\Access\Meta\FieldFormat,
     *     nullable: bool,
     *     isPersonalData: bool,
     *     required: bool,
     *     requiredDefault: ?string,
     *     enumSourceEntity: ?string,
     *     computed: bool,
     * }> In creation order - that order becomes field display order via
     *     DbEntityMetaProvider's default Layout. "required"/"requiredDefault"
     *     son la regla de negocio "Requerido" - completamente separada de
     *     "nullable", que solo describe la columna física. "enumSourceEntity"
     *     (B034) solo tiene contenido real cuando type === 'enum' - ver
     *     FieldDefinition::$enumSourceEntity. "computed" (B036) - ver
     *     FieldDefinition::$computed.
     */
    public function findReadyFields(string $entityDefinitionId): array;
}
