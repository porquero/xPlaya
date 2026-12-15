<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/** One value an operation accepts from the rule that calls it. */
final class OperationParam
{
    public const TYPES = ['string', 'number', 'boolean'];

    public function __construct(
        public readonly string $name,
        public readonly string $type = 'string',
        public readonly bool $required = true,
    ) {
    }
}
