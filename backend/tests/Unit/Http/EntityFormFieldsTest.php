<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\LabelResolver;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Http\EntityFormFields;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\LocaleContext;

/**
 * PHP puro, sin base: EntityFormFields no hace I/O propio (su propio
 * docblock), asi que un EntityMeta armado a mano alcanza (mismo criterio
 * que MenuBuilderTest para Http\Labels - una real con un
 * LabelGatewayInterface fake que nunca tiene la clave pedida).
 *
 * El foco es la logica nueva: que $editableFields/$recordExists
 * decidan EntityFormField::$editable, y que un campo ausente de
 * $currentValues (no legible para este actor) desaparezca del todo en un
 * registro existente sin desaparecer en un formulario de alta en blanco,
 * donde esa misma ausencia solo significa "todavia no se escribio nada".
 */
final class EntityFormFieldsTest extends TestCase
{
    public function test_a_field_not_in_editable_fields_is_rendered_read_only_on_an_existing_record(): void
    {
        $fields = $this->build()->build(
            $this->accountMeta(),
            currentValues: ['name' => 'Acme', 'industry' => 'Tech', 'creditLimit' => '100.00', 'assignedUserId' => null, 'parentId' => null, 'active' => true],
            assignableUsers: [],
            editableFields: ['name', 'assignedUserId', 'parentId', 'active'],
            recordExists: true,
        );
        $byName = array_column($fields, null, 'name');

        self::assertFalse($byName['industry']->editable);
        self::assertSame('Tech', $byName['industry']->value, 'still shown, just not submittable');
        self::assertFalse($byName['creditLimit']->editable);
        self::assertTrue($byName['name']->editable);
    }

    public function test_a_field_not_in_editable_fields_is_omitted_entirely_on_a_new_record(): void
    {
        $fields = $this->build()->build(
            $this->accountMeta(),
            currentValues: [],
            assignableUsers: [],
            editableFields: ['name'],
            recordExists: false,
        );

        self::assertSame(['name'], array_column($fields, 'name'), 'nothing to show read-only for a record that does not exist yet');
    }

    public function test_a_field_absent_from_current_values_is_omitted_on_an_existing_record_even_if_editable(): void
    {
        // creditLimit missing from $currentValues altogether simulates
        // DataAccess::find() having masked it out as unreadable
        // (RowMapper::toPayload()) - not shown at all,
        // regardless of what $editableFields says.
        $fields = $this->build()->build(
            $this->accountMeta(),
            currentValues: ['name' => 'Acme', 'industry' => 'Tech', 'assignedUserId' => null, 'parentId' => null, 'active' => true],
            assignableUsers: [],
            editableFields: ['name', 'industry', 'creditLimit', 'assignedUserId', 'parentId', 'active'],
            recordExists: true,
        );

        self::assertNotContains('creditLimit', array_column($fields, 'name'));
    }

    public function test_a_field_absent_from_current_values_still_shows_on_a_blank_new_record(): void
    {
        // The opposite of the test above: on a brand new record $currentValues
        // is legitimately [] for every field - that must not be confused
        // with "unreadable" the way it is on an edit.
        $fields = $this->build()->build(
            $this->accountMeta(),
            currentValues: [],
            assignableUsers: [],
            editableFields: ['name', 'industry', 'creditLimit', 'assignedUserId', 'parentId', 'active'],
            recordExists: false,
        );

        self::assertContains('creditLimit', array_column($fields, 'name'));
    }

    public function test_the_assigned_user_select_widget_respects_editable_too(): void
    {
        $fields = $this->build()->build(
            $this->accountMeta(),
            currentValues: ['name' => 'Acme', 'industry' => 'Tech', 'creditLimit' => '1.00', 'assignedUserId' => 'u1', 'parentId' => null, 'active' => true],
            assignableUsers: [['id' => 'u1', 'name' => 'Ana']],
            editableFields: ['name', 'industry', 'creditLimit', 'parentId', 'active'],
            recordExists: true,
        );
        $byName = array_column($fields, null, 'name');

        self::assertSame('select', $byName['assignedUserId']->widget);
        self::assertFalse($byName['assignedUserId']->editable);
    }

    public function test_the_relation_widget_respects_editable_too(): void
    {
        $fields = $this->build()->build(
            $this->accountMeta(),
            currentValues: ['name' => 'Acme', 'industry' => 'Tech', 'creditLimit' => '1.00', 'assignedUserId' => null, 'parentId' => 'p1', 'active' => true],
            assignableUsers: [],
            relationLabels: ['parentId' => 'Cuenta matriz'],
            editableFields: ['name', 'industry', 'creditLimit', 'assignedUserId', 'active'],
            recordExists: true,
        );
        $byName = array_column($fields, null, 'name');

        self::assertSame('relation', $byName['parentId']->widget);
        self::assertFalse($byName['parentId']->editable);
        self::assertSame('Cuenta matriz', $byName['parentId']->relationLabel);
    }

    /**
     * B034: un campo Lista con entidad fuente (FieldDefinition::
     * $enumSourceEntity) usa las opciones YA RESUELTAS que le llegan en
     * $enumSourceOptions - EntityFormFields sigue sin hacer ningún I/O
     * propio, mismo criterio que assignedUserId/$assignableUsers.
     */
    public function test_the_enum_source_select_widget_uses_the_pre_resolved_options(): void
    {
        $fields = $this->build()->build(
            $this->vendorMetaWithEnumSource(),
            currentValues: ['name' => 'Acme', 'office' => 'off-1'],
            assignableUsers: [],
            editableFields: ['name', 'office'],
            recordExists: true,
            enumSourceOptions: ['office' => [['value' => 'off-1', 'label' => 'Casa central'], ['value' => 'off-2', 'label' => 'Sucursal norte']]],
        );
        $byName = array_column($fields, null, 'name');

        self::assertSame('select', $byName['office']->widget);
        self::assertSame('off-1', $byName['office']->value);
        self::assertSame(
            [['value' => 'off-1', 'label' => 'Casa central'], ['value' => 'off-2', 'label' => 'Sucursal norte']],
            $byName['office']->options,
        );
    }

    /**
     * Sin ninguna opción resuelta todavía (actor sin Read sobre la
     * entidad fuente, o esa entidad sin registros) degrada a texto libre
     * - misma degradación que un Enum con catálogo estático vacío.
     */
    public function test_the_enum_source_select_widget_falls_back_to_free_text_without_any_option(): void
    {
        $fields = $this->build()->build(
            $this->vendorMetaWithEnumSource(),
            currentValues: ['name' => 'Acme', 'office' => null],
            assignableUsers: [],
            editableFields: ['name', 'office'],
            recordExists: true,
            enumSourceOptions: [],
        );
        $byName = array_column($fields, null, 'name');

        self::assertSame('text', $byName['office']->widget);
    }

    private function vendorMetaWithEnumSource(): EntityMeta
    {
        return new EntityMeta(
            name: 'Vendor',
            table: 'vendor',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [
                new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
                new FieldDefinition('name', 'name', FieldType::String, FieldVisibility::Standard, nullable: false),
                new FieldDefinition('office', 'office', FieldType::Enum, FieldVisibility::Standard, enumSourceEntity: 'Office'),
            ],
            relations: [],
            layout: new Layout(
                listFields: ['name'],
                detailFields: ['name', 'office'],
            ),
        );
    }

    private function accountMeta(): EntityMeta
    {
        return new EntityMeta(
            name: 'Account',
            table: 'account',
            supportsOwnScope: true,
            supportsTeamScope: true,
            fields: [
                new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
                new FieldDefinition('name', 'name', FieldType::String, FieldVisibility::Standard, nullable: false),
                new FieldDefinition('industry', 'industry', FieldType::String, FieldVisibility::Standard),
                new FieldDefinition('creditLimit', 'credit_limit', FieldType::Decimal, FieldVisibility::Standard),
                new FieldDefinition('assignedUserId', 'assigned_user_id', FieldType::Id, FieldVisibility::Standard),
                new FieldDefinition('parentId', 'parent_id', FieldType::Id, FieldVisibility::Standard),
                new FieldDefinition('active', 'active', FieldType::Bool, FieldVisibility::Standard, nullable: false),
            ],
            relations: [
                new RelationDefinition('parent', RelationType::BelongsTo, 'Account'),
            ],
            layout: new Layout(
                listFields: ['name'],
                detailFields: ['name', 'industry', 'creditLimit', 'assignedUserId', 'parentId', 'active'],
            ),
        );
    }

    public function test_a_polymorphic_parent_is_one_control_with_its_type(): void
    {
        $meta = new EntityMeta(
            name: 'Task',
            table: 'task',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [
                new FieldDefinition('parentType', 'parent_type', FieldType::String, FieldVisibility::Standard),
                new FieldDefinition('parentId', 'parent_id', FieldType::Id, FieldVisibility::Standard),
            ],
            relations: [new RelationDefinition('parent', RelationType::LinkParent, '*')],
            layout: new Layout(listFields: [], detailFields: ['parentType', 'parentId']),
        );
        $types = [['value' => 'Account', 'label' => 'Cliente']];

        $fields = $this->build()->build(
            $meta,
            currentValues: ['parentType' => 'Account', 'parentId' => 'abc'],
            assignableUsers: [],
            relationLabels: ['parentId' => 'Acme'],
            editableFields: ['parentType', 'parentId'],
            recordExists: true,
            parentTypes: $types,
        );

        self::assertSame(['parentId'], array_column($fields, 'name'));
        self::assertSame('parentLink', $fields[0]->widget);
        self::assertSame('Account', $fields[0]->relationTarget);
        self::assertSame('Acme', $fields[0]->relationLabel);
        self::assertSame($types, $fields[0]->options);

        $plain = $this->build()->build($meta, [], [], editableFields: ['parentType', 'parentId']);
        self::assertSame(['parentType', 'parentId'], array_column($plain, 'name'), 'without types the columns stay separate');
    }

    private function build(): EntityFormFields
    {
        $labelGateway = new class implements LabelGatewayInterface {
            public function findAll(string $locale): array
            {
                return [];
            }
        };
        $labels = new Labels(new LabelResolver($labelGateway), new LocaleContext(new RequestStack(), 'es_ES', ['es_ES']));

        return new EntityFormFields($labels);
    }
}
