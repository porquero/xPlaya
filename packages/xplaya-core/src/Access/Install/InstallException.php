<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Install;

/**
 * The installation could not go on. The code says why (the screen translates
 * it), the field errors point at what to correct.
 */
final class InstallException extends \RuntimeException
{
    /** @param array<string, string> $fieldErrors Property of InstallInput => error code. */
    public function __construct(
        public readonly string $reason,
        public readonly string $detail = '',
        public readonly array $fieldErrors = [],
    ) {
        parent::__construct($detail === '' ? $reason : $reason . ': ' . $detail);
    }
}
