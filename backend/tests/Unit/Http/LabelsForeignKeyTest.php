<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\Exception\UnknownEntityException;
use Xplaya\Core\Access\LabelResolver;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\LocaleContext;

/**
 * El campo que guarda la clave de una relación ("accountId") no tiene una
 * etiqueta propia cargada: en vez de mostrar "Account id", se muestra el
 * nombre de la entidad a la que apunta. Una etiqueta cargada siempre gana.
 */
final class LabelsForeignKeyTest extends TestCase
{
    public function test_a_foreign_key_field_without_label_shows_the_target_entity_label(): void
    {
        $labels = $this->labels(['Account' => 'Cuenta']);

        self::assertSame('Cuenta', $labels->resolve('Contact.accountId'));
    }

    public function test_a_loaded_label_for_the_field_wins(): void
    {
        $labels = $this->labels(['Account' => 'Cuenta', 'Contact.accountId' => 'Empresa']);

        self::assertSame('Empresa', $labels->resolve('Contact.accountId'));
    }

    public function test_a_label_loaded_for_the_relation_is_used_when_the_field_has_none(): void
    {
        $labels = $this->labels(['Account' => 'Cuenta', 'Contact.account' => 'Cliente']);

        self::assertSame('Cliente', $labels->resolve('Contact.accountId'));
    }

    public function test_a_field_that_is_not_a_relation_key_is_humanized_as_always(): void
    {
        $labels = $this->labels([]);

        self::assertSame('Credit limit', $labels->resolve('Contact.creditLimit'));
        self::assertSame('Other id', $labels->resolve('Contact.otherId'), 'sin relación que lo explique, se humaniza');
        self::assertSame('Id', $labels->resolve('Contact.Id'));
    }

    /** @param array<string, string> $loaded clave => etiqueta cargada en es_ES */
    private function labels(array $loaded): Labels
    {
        $gateway = new class($loaded) implements LabelGatewayInterface {
            /** @param array<string, string> $loaded */
            public function __construct(private readonly array $loaded)
            {
            }

            public function findAll(string $locale): array
            {
                return $locale === 'es_ES' ? $this->loaded : [];
            }
        };

        $contact = new EntityMeta(
            name: 'Contact',
            table: 'contact',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: [new FieldDefinition('accountId', 'account_id', FieldType::Id)],
            relations: [new RelationDefinition('account', RelationType::BelongsTo, 'Account')],
            layout: new Layout(listFields: ['accountId'], detailFields: ['accountId']),
        );

        $entities = new class($contact) implements EntityMetaProviderInterface {
            public function __construct(private readonly EntityMeta $contact)
            {
            }

            public function get(string $entityType): EntityMeta
            {
                return $entityType === 'Contact' ? $this->contact : throw new UnknownEntityException($entityType);
            }

            public function has(string $entityType): bool
            {
                return $entityType === 'Contact';
            }

            public function all(): array
            {
                return ['Contact' => $this->contact];
            }

            public function invalidate(): void
            {
            }
        };

        return new Labels(new LabelResolver($gateway), new LocaleContext(new RequestStack(), 'es_ES', ['es_ES']), $entities);
    }
}
