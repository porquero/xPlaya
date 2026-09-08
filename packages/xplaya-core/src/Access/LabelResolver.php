<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\Contract\LabelResolverInterface;

/**
 * See LabelResolverInterface's docblock for why this is not built on
 * Symfony's Translation component. Lives directly in Access, not
 * Infrastructure, for the same reason ScopeResolver does: it only composes
 * another Access\Contract interface, so it has nothing to gain from - and
 * deptrac would refuse - sitting in a layer Access is not allowed to
 * import (docs/11 §3).
 */
final class LabelResolver implements LabelResolverInterface
{
    public function __construct(
        private readonly LabelGatewayInterface $gateway,
    ) {
    }

    public function resolve(string $key, string $locale, string $fallbackLocale, string $default): string
    {
        $primary = $this->gateway->findAll($locale);
        if (isset($primary[$key])) {
            return $primary[$key];
        }

        if ($fallbackLocale !== $locale) {
            $fallback = $this->gateway->findAll($fallbackLocale);
            if (isset($fallback[$key])) {
                return $fallback[$key];
            }
        }

        return $default;
    }
}
