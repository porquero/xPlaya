<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Resolves one label key to display text (docs/27). Deliberately NOT built
 * on Symfony's TranslatorInterface: that component compiles/caches a
 * MessageCatalogue to a file per locale in prod, invalidated by tracking
 * the mtimes of the FILE loaders it knows about - a database-backed source
 * has no file to track, so an edit made through the Label administration
 * screen (Schema\Definition\LabelDefinition) would not reliably take
 * effect without a manual cache clear. That would undermine the whole
 * point of this milestone: administer a label from the browser, see it
 * change immediately, exactly like every other entity in this engine
 * (docs/22, docs/10 §7 - the same reason DbEntityMetaProvider/SchemaGateway
 * read fresh instead of caching the schema catalogue).
 *
 * Access has no Symfony import (docs/00, docs/11 §3 - the deptrac rule this
 * package is built to keep), so "current locale" and "instance default
 * locale" are passed in by the caller (Http\Labels) rather than read here -
 * the same reason DataAccess takes a UserContext instead of reading
 * Symfony Security itself.
 */
interface LabelResolverInterface
{
    /**
     * $key not found for $locale falls back to $fallbackLocale, and finally
     * to $default when neither locale has a row - $default is what makes a
     * missing translation degrade to something readable instead of a blank
     * string or a raw technical key.
     */
    public function resolve(string $key, string $locale, string $fallbackLocale, string $default): string;
}
