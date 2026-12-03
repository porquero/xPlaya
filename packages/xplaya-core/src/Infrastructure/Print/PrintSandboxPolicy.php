<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Print;

use Twig\Sandbox\SecurityPolicy;
use Twig\Sandbox\SecurityPolicyInterface;
use Xplaya\Core\Access\Print\PrintRecord;

/**
 * Twig's own policy forbids reading ANY property of an object, and a printed
 * record is an object whose "properties" are the fields of an entity. This
 * wraps the standard policy and lifts only that one rule, and only for
 * PrintRecord. No method of any object can be called, except the conversion
 * to text of a record.
 */
final class PrintSandboxPolicy implements SecurityPolicyInterface
{
    private readonly SecurityPolicy $inner;

    /**
     * @param list<string> $tags
     * @param list<string> $filters
     * @param list<string> $tests
     */
    public function __construct(array $tags, array $filters, array $tests)
    {
        $this->inner = new SecurityPolicy($tags, $filters, [PrintRecord::class => ['__toString']], [], [], $tests);
        // Strict: `extends`, `use`, the `attribute`/`block`/`parent` functions and every test
        // must be allowed explicitly, so nothing is allowed by Twig's own history.
        $this->inner->setStrict(true);
    }

    public function checkSecurity($tags, $filters, $functions, array $tests = []): void
    {
        $this->inner->checkSecurity($tags, $filters, $functions, $tests);
    }

    public function checkMethodAllowed($obj, $method): void
    {
        $this->inner->checkMethodAllowed($obj, $method);
    }

    public function checkPropertyAllowed($obj, $property): void
    {
        if ($obj instanceof PrintRecord) {
            return;
        }

        $this->inner->checkPropertyAllowed($obj, $property);
    }
}
