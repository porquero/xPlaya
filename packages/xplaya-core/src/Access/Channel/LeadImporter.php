<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

use Xplaya\Core\Access\Contract\ChannelGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;

/** Brings one lead into the destination entity: from Meta, or from a sample to try the settings. */
final class LeadImporter
{
    public const SAMPLE_ID = 'lead_prueba';

    public function __construct(
        private readonly ChannelGatewayInterface $gateway,
        private readonly SecretCipherInterface $cipher,
        private readonly GraphClient $graph,
        private readonly EntityMetaProviderInterface $entities,
        private readonly ChannelActor $actors,
        private readonly LeadStore $store,
        private readonly LeadMapper $mapper = new LeadMapper(),
    ) {
    }

    public function isReady(): bool
    {
        return LeadConfig::fromArray($this->gateway->leadConfig())->isComplete() && $this->gateway->encryptedPageToken() !== null;
    }

    /** @throws ChannelEventFailedException */
    public function fromMeta(string $leadId, bool $write = true): LeadResult
    {
        if (preg_match('/^\d{1,30}$/', $leadId) !== 1) {
            throw new ChannelEventFailedException('El identificador del formulario (leadgen_id) son solo números.', true);
        }
        $stored = $this->gateway->encryptedPageToken();
        $token = $stored === null ? null : $this->cipher->decrypt($stored);
        if ($token === null) {
            throw new ChannelEventFailedException('Falta el token de página, o hay que guardarlo de nuevo.', true);
        }
        $version = $this->gateway->settings()->graphVersion;
        $lead = $this->graph->get($version, $leadId, ['fields' => 'created_time,field_data,form_id,platform'], $token);

        // Meta may refuse the ad data without the permission for it; the lead is saved all the same.
        try {
            $ad = $this->graph->get($version, $leadId, ['fields' => 'campaign_name,ad_name'], $token);
        } catch (ChannelEventFailedException) {
            $ad = [];
        }

        $text = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        $answers = [];
        foreach (is_array($lead['field_data'] ?? null) ? $lead['field_data'] : [] as $item) {
            if (is_array($item) && is_array($item['values'] ?? null)) {
                $answers[$text($item['name'] ?? '')] = implode(', ', array_map($text, $item['values']));
            }
        }

        return $this->save('lead_' . $leadId, $answers, [
            'formId' => $text($lead['form_id'] ?? ''),
            'platform' => $text($lead['platform'] ?? ''),
            'campaign' => $text($ad['campaign_name'] ?? ''),
            'ad' => $text($ad['ad_name'] ?? ''),
        ], $write);
    }

    /**
     * @param array<string, string> $answers question => answer
     * @throws ChannelEventFailedException
     */
    public function sample(array $answers, bool $write = false): LeadResult
    {
        return $this->save(self::SAMPLE_ID, $answers, ['campaign' => 'Campaña de prueba'], $write);
    }

    /**
     * @param array<string, string> $answers
     * @param array<string, string> $context
     */
    private function save(string $externalId, array $answers, array $context, bool $write): LeadResult
    {
        $config = LeadConfig::fromArray($this->gateway->leadConfig());
        if (!$config->isComplete() || !$this->entities->has($config->entityType)) {
            throw new ChannelEventFailedException('Falta configurar la entidad de destino y el mapeo.', true);
        }
        $actor = $this->actors->for($config->serviceUserId);
        if ($actor === null) {
            throw new ChannelEventFailedException('La credencial de servicio elegida ya no está activa.', true);
        }
        $values = $this->mapper->map($config, $this->entities->get($config->entityType), $answers, $context);

        return $this->store->upsert($config, $actor, $externalId, $values, $write);
    }
}
