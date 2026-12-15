<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/** A connector or one of its operations was refused. Carries every problem found, not only the first. */
final class InvalidConnectorException extends \InvalidArgumentException
{
    /** @param list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems));
    }

    public static function of(string $problem): self
    {
        return new self([$problem]);
    }
}
