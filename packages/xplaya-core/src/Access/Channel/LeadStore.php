<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;

/**
 * Creates or updates a record by its external identifier. An update never
 * writes empty values over data and never puts the status back to "new".
 */
final class LeadStore
{
    public function __construct(private readonly DataAccessInterface $dataAccess)
    {
    }

    /**
     * Marks the record as derived, creating it if there is none. A status
     * other than "new" is left alone.
     *
     * @param array<string, string> $values what a new record starts with
     * @return ?string the record id
     */
    public function derive(LeadConfig $config, UserContext $actor, string $externalId, array $values): ?string
    {
        $statusField = $config->fields['status'] ?? null;
        $derived = $config->values['statusDerived'] ?? '';
        if ($statusField !== null && $derived !== '') {
            $values[$statusField] = $derived;
        }

        try {
            $found = $this->dataAccess->list($config->entityType, new QueryCriteria(filters: [$config->externalIdField => $externalId], limit: 2), $actor)->rows;
            if ($found === []) {
                return $this->upsert($config, $actor, $externalId, $values)->recordId;
            }
            $id = (string) $found[0]['id'];
            if ($statusField !== null && $derived !== '' && ($found[0][$statusField] ?? null) === ($config->values['statusNew'] ?? '')) {
                $this->dataAccess->update($config->entityType, $id, [$statusField => $derived], $actor);
            }

            return $id;
        } catch (AccessException $e) {
            throw new ChannelEventFailedException(sprintf('No se pudo derivar el registro (%s).', (new \ReflectionClass($e))->getShortName()), true);
        }
    }

    /** @param array<string, string> $values */
    public function upsert(LeadConfig $config, UserContext $actor, string $externalId, array $values, bool $write = true): LeadResult
    {
        $values = array_filter($values, static fn (string $value): bool => $value !== '');
        $idField = $config->externalIdField;
        unset($values[$idField]);

        try {
            $found = $this->dataAccess->list($config->entityType, new QueryCriteria(filters: [$idField => $externalId], limit: 2), $actor)->rows;
            if (count($found) > 1) {
                throw new ChannelEventFailedException('Hay más de un registro con el mismo identificador externo.', true);
            }

            if ($found !== []) {
                $id = (string) $found[0]['id'];
                $statusField = $config->fields['status'] ?? null;
                if ($statusField !== null) {
                    unset($values[$statusField]);
                }
                if ($write && $values !== []) {
                    $this->dataAccess->update($config->entityType, $id, $values, $actor);
                }

                return new LeadResult(false, $id, $values, $write);
            }

            $values[$idField] = $externalId;
            $id = $write ? $this->dataAccess->create($config->entityType, $values, $actor) : null;

            return new LeadResult(true, $id, $values, $write);
        } catch (AccessException $e) {
            // The engine's message may quote the value, so only its kind is kept.
            throw new ChannelEventFailedException(
                sprintf('No se pudo guardar el registro (%s). Revisa el mapeo y los permisos de la credencial.', (new \ReflectionClass($e))->getShortName()),
                true,
            );
        }
    }
}
