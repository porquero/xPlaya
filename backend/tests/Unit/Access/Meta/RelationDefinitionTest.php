<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Meta;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;

/**
 * PHP puro, sin base: effectiveShowCreateButton()/effectiveShowAttachButton()
 * (B048) no hacen ningún I/O propio - la cadena completa (excepción de
 * esta relación puntual, si no el default de la entidad hija, si no
 * mostrado) vive resuelta entera en estos dos métodos, así que un
 * RelationDefinition armado a mano alcanza. La resolución de qué DEFAULT
 * pasar (el de Access\Meta\Layout de la entidad hija) es responsabilidad
 * de quien llama (Http\Controller\EntityDetailPageController::
 * relatedSections()), no de acá.
 */
final class RelationDefinitionTest extends TestCase
{
    public function test_show_create_button_null_inherits_the_given_default(): void
    {
        $relation = new RelationDefinition('hijos', RelationType::HasMany, 'Hijo');

        self::assertTrue($relation->effectiveShowCreateButton(true));
        self::assertFalse($relation->effectiveShowCreateButton(false));
    }

    public function test_show_create_button_explicit_value_wins_over_the_default(): void
    {
        $shown = new RelationDefinition('hijos', RelationType::HasMany, 'Hijo', showCreateButton: true);
        $hidden = new RelationDefinition('hijos', RelationType::HasMany, 'Hijo', showCreateButton: false);

        self::assertTrue($shown->effectiveShowCreateButton(false), 'true explícito pisa un default en false');
        self::assertFalse($hidden->effectiveShowCreateButton(true), 'false explícito pisa un default en true');
    }

    public function test_show_attach_button_follows_the_same_rule_independently_of_create(): void
    {
        $relation = new RelationDefinition('hijos', RelationType::HasMany, 'Hijo', showCreateButton: false, showAttachButton: null);

        self::assertFalse($relation->effectiveShowCreateButton(true), 'showCreateButton explícito no se toca');
        self::assertTrue($relation->effectiveShowAttachButton(true), 'showAttachButton null propio sigue heredando su propio default, sin mezclarse con showCreateButton');
    }
}
