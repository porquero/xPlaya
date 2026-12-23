<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Channel\ChannelActor;
use Xplaya\Core\Access\Channel\ChannelEventFailedException;
use Xplaya\Core\Access\Channel\LeadConfig;
use Xplaya\Core\Access\Channel\LeadFields;
use Xplaya\Core\Access\Channel\LeadImporter;
use Xplaya\Core\Access\Channel\LeadMapper;
use Xplaya\Core\Access\Channel\LeadResult;
use Xplaya\Core\Access\Contract\ChannelGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\ScopeResolverInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\UserContext;

/** Where the forms of the lead ads are saved: validated against the real fields and permissions, and tried out. */
final class LeadConfigAdministrator
{
    public function __construct(
        private readonly ChannelGatewayInterface $gateway,
        private readonly EntityMetaProviderInterface $entities,
        private readonly ChannelActor $actors,
        private readonly ScopeResolverInterface $scopes,
        private readonly DataAccessInterface $dataAccess,
        private readonly LeadImporter $importer,
    ) {
    }

    public function config(): LeadConfig
    {
        return LeadConfig::fromArray($this->gateway->leadConfig());
    }

    /** @return array<string, string> */
    public function serviceUsers(): array
    {
        return $this->gateway->serviceUsers();
    }

    /**
     * @return array{problems: list<string>, warnings: list<string>} nothing is saved unless there are no problems
     */
    public function save(LeadConfig $config): array
    {
        $problems = [];
        $actor = $this->actors->for($config->serviceUserId);
        if ($actor === null) {
            $problems[] = 'Elige una credencial de servicio activa.';
        }
        if (preg_match('/^\d{1,4}$/', $config->countryCode) !== 1) {
            $problems[] = 'El código de país son solo números, por ejemplo 56.';
        }
        if (!$this->entities->has($config->entityType)) {
            return ['problems' => [...$problems, 'Elige la entidad de destino.'], 'warnings' => []];
        }
        $meta = $this->entities->get($config->entityType);
        $fields = LeadFields::of($meta);

        $idField = $fields[$config->externalIdField] ?? null;
        if ($idField === null || $idField->type !== FieldType::String || $idField->format !== null) {
            $problems[] = 'El identificador externo tiene que ser un campo de texto simple de la entidad.';
        }
        if ($config->writtenFields() === []) {
            $problems[] = 'Indica al menos a qué campo va un dato o una pregunta.';
        }
        foreach ($config->fields as $data => $name) {
            if (!in_array($data, LeadConfig::DATA, true) || !isset($fields[$name])) {
                $problems[] = sprintf('El campo "%s" no existe en la entidad o no se puede escribir.', $name);
            }
        }
        $used = [...array_values($config->fields), $config->externalIdField];
        if (count($used) !== count(array_unique($used))) {
            $problems[] = 'Cada campo puede recibir un solo dato, y el identificador externo no puede recibir ninguno.';
        }
        $reserved = [$config->externalIdField, ...array_values(array_intersect_key($config->fields, array_flip(LeadConfig::AUTOMATIC)))];
        foreach ($config->questions as $question => $name) {
            if (LeadMapper::questionKey($question) === '' || !isset($fields[$name])) {
                $problems[] = sprintf('La pregunta "%s" no tiene un campo válido.', $question);
            } elseif (in_array($name, $reserved, true)) {
                $problems[] = sprintf('La pregunta "%s" apunta a un campo que el módulo llena solo.', $question);
            }
        }
        $problems = [...$problems, ...$this->valueProblems($config, $fields)];
        if ($problems === [] && $actor !== null) {
            $problems = $this->permissionProblems($config, $actor);
        }
        if ($problems !== []) {
            return ['problems' => $problems, 'warnings' => []];
        }

        $this->gateway->saveLeadConfig($config->toArray());

        return ['problems' => [], 'warnings' => $this->warnings($config, $meta)];
    }

    /**
     * @param array<string, string> $answers
     * @return array{result: ?LeadResult, problem: ?string}
     */
    public function test(?string $leadId, array $answers, bool $write): array
    {
        if ($write && !$this->gateway->settings()->enabled) {
            return ['result' => null, 'problem' => 'Con el módulo deshabilitado solo se puede simular. Habilítalo para guardar.'];
        }
        try {
            $result = $leadId !== null ? $this->importer->fromMeta($leadId, $write) : $this->importer->sample($answers, $write);
        } catch (ChannelEventFailedException $e) {
            return ['result' => null, 'problem' => $e->getMessage()];
        }

        return ['result' => $result, 'problem' => null];
    }

    /**
     * @param array<string, \Xplaya\Core\Access\Meta\FieldDefinition> $fields
     * @return list<string>
     */
    private function valueProblems(LeadConfig $config, array $fields): array
    {
        $problems = [];
        foreach (['origin' => ['originForm', 'originFacebook', 'originInstagram'], 'status' => ['statusNew', 'statusDerived']] as $data => $keys) {
            $field = $fields[$config->fields[$data] ?? ''] ?? null;
            if ($field === null) {
                continue;
            }
            $label = $data === 'origin' ? 'origen' : 'estado';
            if (($config->values[$keys[0]] ?? '') === '') {
                $problems[] = sprintf('Indica el valor de %s que se escribe al recibir un formulario.', $label);
            }
            $allowed = array_map(static fn ($option): string => $option->value, $field->enumOptions);
            foreach ($keys as $key) {
                $value = $config->values[$key] ?? '';
                if ($value !== '' && $allowed !== [] && !in_array($value, $allowed, true)) {
                    $problems[] = sprintf('"%s" no es un valor de la lista de %s. Valores: %s.', $value, $label, implode(', ', $allowed));
                }
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private function permissionProblems(LeadConfig $config, UserContext $actor): array
    {
        $problems = [];
        if (!$this->scopes->resolve($actor, $config->entityType, Action::Read)->fullAccess) {
            $problems[] = 'La credencial tiene que poder leer todos los registros de la entidad; si no, habrá duplicados.';
        }
        if (!$this->dataAccess->canEditAny($config->entityType, $actor)) {
            $problems[] = 'La credencial no puede editar registros de la entidad.';
        }
        try {
            $creatable = $this->dataAccess->creatableFieldNames($config->entityType, $actor);
        } catch (AccessException) {
            $creatable = [];
        }
        $missing = array_diff([$config->externalIdField, ...$config->writtenFields()], $creatable);
        if ($missing !== []) {
            $problems[] = sprintf('La credencial no puede crear registros con estos campos: %s.', implode(', ', $missing));
        }

        return $problems;
    }

    /** @return list<string> */
    private function warnings(LeadConfig $config, EntityMeta $meta): array
    {
        $filled = [...$config->writtenFields(), $config->externalIdField];
        $empty = [];
        foreach ($meta->fields as $field) {
            if ($field->visibility === FieldVisibility::Standard && $field->required && $field->requiredDefault === null
                && !in_array($field->logicalName, $filled, true)) {
                $empty[] = $field->logicalName;
            }
        }

        return $empty === [] ? [] : [sprintf('Estos campos requeridos no los llena nada y el guardado puede fallar: %s.', implode(', ', $empty))];
    }
}
