<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** What the model answered, only if it has exactly the shape that was asked for. */
final class AgentReply
{
    private const MAX_TEXT = 2000;

    /** @param array<string, string> $data */
    public function __construct(
        public readonly string $text,
        public readonly array $data,
        public readonly string $summary,
        public readonly bool $handOff,
    ) {
    }

    /** Null when it is not usable: nothing of it may be saved then. */
    public static function parse(string $raw): ?self
    {
        // Some providers wrap the JSON in a code block.
        $raw = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($raw)));
        $json = json_decode($raw, true);
        if (!is_array($json)
            || !is_string($json['respuesta'] ?? null) || trim($json['respuesta']) === ''
            || !is_array($json['datos'] ?? null)
            || !is_string($json['resumen'] ?? null)
            || !is_bool($json['derivar'] ?? null)) {
            return null;
        }
        $data = [];
        foreach ($json['datos'] as $key => $value) {
            if (is_string($value) && trim($value) !== '') {
                $data[(string) $key] = trim($value);
            }
        }

        return new self(mb_substr(trim($json['respuesta']), 0, self::MAX_TEXT), $data, trim($json['resumen']), $json['derivar']);
    }
}
