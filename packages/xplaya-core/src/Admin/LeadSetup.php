<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Channel\LeadConfig;
use Xplaya\Core\Access\Channel\LeadFields;
use Xplaya\Core\Access\Channel\LeadMapper;
use Xplaya\Core\Access\Contract\ChannelGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\LabelAdminGatewayInterface;
use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\Contract\ServiceCredentialGatewayInterface;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\UserContext;

/**
 * Leaves the channels ready to save records in one step: the Lead entity with
 * its fields and list values, the service credential with its role, and the
 * mapping. An existing Lead keeps everything it has; only what is missing is
 * added, so running it again changes nothing.
 */
final class LeadSetup
{
    public const ENTITY = 'Lead';
    public const ACTOR_NAME = 'Canales Meta';

    /** data => [new field, type, format, Spanish label, English label, other names it may already have] */
    private const FIELDS = [
        'externalId' => ['externalId', FieldType::String, null, 'Identificador externo', 'External identifier', ['idExterno', 'identificadorExterno']],
        'name' => ['name', FieldType::String, null, 'Nombre', 'Name', ['nombre', 'nombreCompleto']],
        'phone' => ['phone', FieldType::String, FieldFormat::Phone, 'Teléfono', 'Phone', ['telefono', 'celular', 'fono']],
        'email' => ['email', FieldType::String, FieldFormat::Email, 'Correo', 'Email', ['correo', 'correoElectronico']],
        'detail' => ['detail', FieldType::Text, null, 'Detalle', 'Detail', ['detalle']],
        'campaign' => ['campaign', FieldType::String, null, 'Campaña', 'Campaign', ['campana']],
        'origin' => ['origin', FieldType::Enum, null, 'Origen', 'Source', ['origen']],
        'status' => ['status', FieldType::Enum, null, 'Estado', 'Status', ['estado']],
        'summary' => ['summary', FieldType::Text, null, 'Resumen', 'Summary', ['resumen']],
    ];

    /** value key => [data, value to add, label, other ways it may be written] */
    private const VALUES = [
        'originForm' => ['origin', 'formulario', 'Formulario', ['form']],
        'originFacebook' => ['origin', 'facebook', 'Facebook', []],
        'originInstagram' => ['origin', 'instagram', 'Instagram', []],
        'statusNew' => ['status', 'nuevo', 'Nuevo', ['new']],
        'statusDerived' => ['status', 'derivado', 'Derivado', ['derived']],
    ];

    public function __construct(
        private readonly SchemaSynchronizer $schema,
        private readonly EntityMetaProviderInterface $entities,
        private readonly LabelGatewayInterface $labels,
        private readonly LabelAdminGatewayInterface $labelAdmin,
        private readonly IdGeneratorInterface $ids,
        private readonly ChannelGatewayInterface $gateway,
        private readonly ServiceCredentialGatewayInterface $credentials,
        private readonly PermissionAdministrator $permissions,
        private readonly DataAccessInterface $dataAccess,
        private readonly LeadConfigAdministrator $leads,
    ) {
    }

    /**
     * @return array{done: list<string>, problems: list<string>, warnings: list<string>}
     */
    public function run(UserContext $admin): array
    {
        $done = [];
        try {
            $entity = $this->existingEntity();
            if ($entity === null) {
                $entity = self::ENTITY;
                $this->schema->createEntity($entity, 'lead', label: 'Lead', labelPlural: 'Leads');
                $done[] = 'Se creó la entidad Lead.';
            }
            // Only name and detail: nobody has arranged its list yet.
            $untouched = array_diff(array_keys(LeadFields::of($this->entities->get($entity))), ['name', 'detail']) === [];

            $saved = $this->leads->config();
            $same = $saved->entityType === $entity;
            [$fields, $added] = $this->fields($entity, $same ? $saved : new LeadConfig());
            if ($added !== []) {
                $done[] = sprintf('Campos agregados: %s.', implode(', ', $added));
            }
            if ($untouched) {
                $this->schema->setListColumns($entity, array_values(array_filter([
                    'name', $fields['phone'] ?? null, $fields['origin'] ?? null, $fields['status'] ?? null,
                ])));
            }
            $values = $this->values($entity, $fields, $same ? $saved->values : []);

            $userId = $saved->serviceUserId;
            if (!isset($this->gateway->serviceUsers()[$userId])) {
                $userId = $this->credential($entity, $admin, $done);
            }

            $externalId = $fields['externalId'];
            unset($fields['externalId']);
            $outcome = $this->leads->save(new LeadConfig(
                $userId,
                $entity,
                $externalId,
                $fields,
                $same ? $saved->questions : [],
                $values,
                $saved->countryCode,
            ));
        } catch (\LogicException | \InvalidArgumentException $e) {
            return ['done' => $done, 'problems' => [$e->getMessage()], 'warnings' => []];
        }

        return ['done' => $done] + $outcome;
    }

    private function existingEntity(): ?string
    {
        $labels = $this->labels->findAll('es_ES');
        foreach ($this->entities->all() as $name => $meta) {
            foreach ([$name, $labels[$name] ?? ''] as $candidate) {
                if (in_array(LeadMapper::questionKey((string) $candidate), ['lead', 'leads'], true)) {
                    return (string) $name;
                }
            }
        }

        return null;
    }

    /**
     * @return array{array<string, string>, list<string>} data => field name, and the labels of what was added
     */
    private function fields(string $entity, LeadConfig $saved): array
    {
        $meta = $this->entities->get($entity);
        $writable = LeadFields::of($meta);
        $labels = $this->labels->findAll('es_ES');
        $taken = [];
        foreach ($meta->fields as $field) {
            $taken[$field->logicalName] = true;
        }

        $chosen = [];
        $missing = [];
        foreach (self::FIELDS as $data => [$name, $type, $format, $label, , $aliases]) {
            $current = $data === 'externalId' ? $saved->externalIdField : ($saved->fields[$data] ?? '');
            $found = isset($writable[$current]) ? $current : $this->find($entity, $data, $writable, $labels, array_values($chosen));
            if ($found !== null) {
                $chosen[$data] = $found;
            } else {
                $missing[] = $data;
            }
        }

        $added = [];
        foreach ($missing as $data) {
            [$name, $type, $format, $label, $english] = self::FIELDS[$data];
            if (isset($taken[$name])) {
                // The name belongs to a field that cannot receive this; the identifier is essential, so it gets another.
                if ($data !== 'externalId') {
                    continue;
                }
                $name = 'channelExternalId';
            }
            $this->schema->addField($entity, $name, strtolower((string) preg_replace('/[A-Z]/', '_$0', $name)), $type, true, isPersonalData: !in_array($data, ['campaign', 'origin', 'status'], true), format: $format, label: $label);
            $this->english($entity . '.' . $name, $english);
            $chosen[$data] = $name;
            $added[] = $label;
        }

        return [$chosen, $added];
    }

    /**
     * @param array<string, FieldDefinition> $writable
     * @param array<string, string> $labels
     * @param list<string> $used
     */
    private function find(string $entity, string $data, array $writable, array $labels, array $used): ?string
    {
        [$name, $type, $format, $label, $english, $aliases] = self::FIELDS[$data];
        $names = array_map(LeadMapper::questionKey(...), [$name, $label, $english, ...$aliases]);
        $fits = static fn (FieldDefinition $field): bool => !in_array($field->logicalName, $used, true)
            && ($data !== 'externalId' || ($field->type === FieldType::String && $field->format === null));

        foreach ($writable as $key => $field) {
            $own = [LeadMapper::questionKey((string) $key), LeadMapper::questionKey($labels[$entity . '.' . $key] ?? '')];
            if ($fits($field) && array_intersect($own, $names) !== []) {
                return (string) $key;
            }
        }
        // A phone or email field under any other name.
        if ($format !== null) {
            $sameFormat = array_filter($writable, static fn (FieldDefinition $field): bool => $field->format === $format && $fits($field));
            if (count($sameFormat) === 1) {
                return (string) array_key_first($sameFormat);
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $saved
     * @return array<string, string>
     */
    private function values(string $entity, array $fields, array $saved): array
    {
        $values = [];
        foreach (self::VALUES as $key => [$data, $value, $label, $aliases]) {
            $field = LeadFields::of($this->entities->get($entity))[$fields[$data] ?? ''] ?? null;
            if ($field === null) {
                continue;
            }
            $options = [];
            foreach ($field->enumOptions as $option) {
                $options[$option->value] = $option->label;
            }
            $current = $saved[$key] ?? '';
            if ($current !== '' && ($field->type !== FieldType::Enum || isset($options[$current]))) {
                $values[$key] = $current;
                continue;
            }
            $values[$key] = $value;
            if ($field->type !== FieldType::Enum) {
                continue;
            }
            $names = array_map(LeadMapper::questionKey(...), [$value, $label, ...$aliases]);
            foreach ($options as $optionValue => $optionLabel) {
                if (array_intersect([LeadMapper::questionKey((string) $optionValue), LeadMapper::questionKey($optionLabel)], $names) !== []) {
                    $values[$key] = (string) $optionValue;
                    continue 2;
                }
            }
            $this->schema->addEnumValue($entity, $field->logicalName, $value, $label);
        }

        return $values;
    }

    /**
     * A credential nobody can sign in with: its token is never created. Its
     * role reads, creates and edits the records of that entity, nothing else.
     *
     * @param list<string> $done
     */
    private function credential(string $entity, UserContext $admin, array &$done): string
    {
        $userId = array_search(self::ACTOR_NAME, $this->gateway->serviceUsers(), true);

        $role = $this->credentials->findRoleByName(self::ACTOR_NAME);
        $roleId = $role['id'] ?? $this->dataAccess->create('Role', [
            'name' => self::ACTOR_NAME,
            'description' => 'Escribe los registros que llegan por los canales de Meta.',
            'isSynthetic' => false,
            'grantsFullEntityAccess' => false,
        ], $admin);
        $this->permissions->saveEntityPermissionMatrix($roleId, [$entity => ['create' => 'all', 'read' => 'all', 'edit' => 'all']]);

        if ($userId === false) {
            $userId = $this->ids->generate();
            $this->credentials->insertServiceCredential($userId, self::ACTOR_NAME, bin2hex(random_bytes(16)), hash('sha256', random_bytes(32)));
            $done[] = 'Se creó la credencial de servicio «Canales Meta», que solo puede ver, crear y editar esos registros.';
        }
        $this->credentials->assignRole((string) $userId, $roleId);

        return (string) $userId;
    }

    private function english(string $key, string $label): void
    {
        $this->labelAdmin->upsert('en-' . substr(sha1($key), 0, 16), $key, 'en_US', $label);
    }
}
