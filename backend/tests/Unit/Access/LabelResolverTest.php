<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\LabelResolver;

/**
 * PHP puro, sin base: LabelResolver solo compone LabelGatewayInterface,
 * asi que un fake alcanza para probar la cadena de fallback completa
 * (docs/27) - locale pedido -> locale default de la instancia -> texto
 * por defecto del llamador.
 */
final class LabelResolverTest extends TestCase
{
    public function test_resolves_from_the_requested_locale_when_present(): void
    {
        $resolver = new LabelResolver($this->fakeGateway([
            'es_ES' => ['Account' => 'Cuenta'],
            'en_US' => ['Account' => 'Account'],
        ]));

        self::assertSame(
            'Cuenta',
            $resolver->resolve('Account', 'es_ES', 'en_US', 'fallback default'),
        );
    }

    public function test_falls_back_to_the_instance_default_locale_when_the_requested_locale_has_no_row(): void
    {
        $resolver = new LabelResolver($this->fakeGateway([
            'es_ES' => ['Account' => 'Cuenta'],
            'fr_FR' => [],
        ]));

        // fr_FR no tiene la clave todavia (nadie la tradujo) - cae al
        // locale default de la instancia (es_ES), no al texto humanizado.
        self::assertSame(
            'Cuenta',
            $resolver->resolve('Account', 'fr_FR', 'es_ES', 'fallback default'),
        );
    }

    public function test_falls_back_to_the_given_default_when_neither_locale_has_the_key(): void
    {
        $resolver = new LabelResolver($this->fakeGateway([
            'es_ES' => [],
            'en_US' => [],
        ]));

        self::assertSame(
            'Credit limit',
            $resolver->resolve('Account.creditLimit', 'es_ES', 'en_US', 'Credit limit'),
        );
    }

    public function test_does_not_consult_the_fallback_locale_a_second_time_when_it_is_the_same_as_the_requested_one(): void
    {
        $calls = 0;
        $gateway = new class ($calls) implements LabelGatewayInterface {
            public function __construct(private int &$calls)
            {
            }

            public function findAll(string $locale): array
            {
                $this->calls++;

                return [];
            }
        };

        $resolver = new LabelResolver($gateway);
        $resolver->resolve('Account', 'es_ES', 'es_ES', 'Cuenta (default)');

        self::assertSame(1, $calls);
    }

    /** @param array<string, array<string, string>> $byLocale */
    private function fakeGateway(array $byLocale): LabelGatewayInterface
    {
        return new class ($byLocale) implements LabelGatewayInterface {
            /** @param array<string, array<string, string>> $byLocale */
            public function __construct(private readonly array $byLocale)
            {
            }

            public function findAll(string $locale): array
            {
                return $this->byLocale[$locale] ?? [];
            }
        };
    }
}
