<?php

declare(strict_types=1);

namespace Xplaya\Core\Security\ServiceCredential;

/**
 * The one moment a service credential's secret exists in plaintext: right
 * after generation, to be shown to whoever is provisioning it (a console
 * command today - see docs/12 section 6). Nothing else in the system ever
 * holds `plaintext` again, and nothing persists it - only `selector` and
 * `verifierHash` are written to `xplaya_user` (ApiTokenCodec::hash()).
 */
final class GeneratedApiToken
{
    public function __construct(
        public readonly string $plaintext,
        public readonly string $selector,
        public readonly string $verifierHash,
    ) {
    }
}
