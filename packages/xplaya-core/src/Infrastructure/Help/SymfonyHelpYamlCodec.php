<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Help;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Xplaya\Core\Access\Contract\HelpYamlCodecInterface;
use Xplaya\Core\Access\Help\InvalidHelpException;

/**
 * symfony/yaml, parsed without any of the flags that build objects: a tag
 * like !php/object is refused instead of instantiating anything.
 */
final class SymfonyHelpYamlCodec implements HelpYamlCodecInterface
{
    public function parse(string $yaml): mixed
    {
        try {
            return Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $e) {
            throw new InvalidHelpException([sprintf('El YAML no es válido: %s', $e->getMessage())]);
        }
    }

    public function dump(array $data): string
    {
        return Yaml::dump($data, 5, 2, Yaml::DUMP_NULL_AS_TILDE);
    }
}
