<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Channel\ChannelEventRow;
use Xplaya\Core\Access\Channel\ChannelSettings;
use Xplaya\Core\Access\Contract\ChannelGatewayInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;

/** Saves and checks the settings of the Meta channels. Secrets are stored encrypted and never read back to a screen. */
final class ChannelAdministrator
{
    private const EVENT_LIMIT = 30;

    public function __construct(
        private readonly ChannelGatewayInterface $gateway,
        private readonly SecretCipherInterface $cipher,
    ) {
    }

    /** The saved settings; the verification token is generated the first time it is needed. */
    public function settings(): ChannelSettings
    {
        if ($this->gateway->settings()->verifyToken === '') {
            $this->regenerateVerifyToken();
        }

        return $this->gateway->settings();
    }

    public function regenerateVerifyToken(): void
    {
        $this->gateway->saveVerifyToken(bin2hex(random_bytes(24)));
    }

    /**
     * A blank secret keeps the stored one.
     *
     * @return list<string> what is wrong; nothing is saved unless it is empty
     */
    public function save(bool $enabled, string $graphVersion, string $appSecret, string $pageToken): array
    {
        $graphVersion = trim($graphVersion);
        $appSecret = trim($appSecret);
        $pageToken = trim($pageToken);
        $problems = [];

        if (preg_match('/^v\d{1,2}\.\d$/', $graphVersion) !== 1) {
            $problems[] = 'La versión de la API tiene la forma "v27.0".';
        }
        if ($enabled && $appSecret === '' && !$this->gateway->settings()->hasAppSecret) {
            $problems[] = 'Para habilitar el módulo hace falta el secreto de la aplicación (App secret): sin él se rechaza todo lo que llega.';
        }
        if ($problems !== []) {
            return $problems;
        }

        $this->gateway->saveSettings(
            $enabled,
            $graphVersion,
            $appSecret === '' ? null : $this->cipher->encrypt($appSecret),
            $pageToken === '' ? null : $this->cipher->encrypt($pageToken),
        );

        return [];
    }

    /** @return list<ChannelEventRow> */
    public function recentEvents(): array
    {
        return $this->gateway->recentEvents(self::EVENT_LIMIT);
    }

    public function retry(string $id): bool
    {
        return $this->gateway->requeue($id);
    }
}
