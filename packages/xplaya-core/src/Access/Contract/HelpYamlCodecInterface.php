<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Help\InvalidHelpException;

/**
 * Reads and writes the YAML form of help entries. The engine does not
 * import the YAML library: this is the one place that knows it exists.
 */
interface HelpYamlCodecInterface
{
    /**
     * Safe parse: never builds objects, and refuses anything that is not
     * plain data.
     *
     * @return mixed What the YAML holds (list or map), untouched.
     * @throws InvalidHelpException With a message that names the line when the YAML is broken.
     */
    public function parse(string $yaml): mixed;

    /** @param array<int|string, mixed> $data */
    public function dump(array $data): string;
}
