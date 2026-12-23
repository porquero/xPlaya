<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** An answer already written for one incoming message. */
final class Reply
{
    public function __construct(
        public readonly string $id,
        public readonly string $text,
        public readonly bool $sent,
    ) {
    }
}
