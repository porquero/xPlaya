<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Xplaya\Core\Admin\SystemRequirements;

/**
 * La tarjeta "Requisitos del sistema" se pinta con los datos reales del PHP
 * que corre el test, sin romperse y con su resumen.
 */
final class SystemRequirementsPageTest extends KernelTestCase
{
    public function test_the_card_renders_with_the_real_environment(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $checks = $container->get(SystemRequirements::class)->checks();
        $html = $container->get(Environment::class)->render('@XplayaCore/admin/settings/_requirements.html.twig', [
            'requirements' => ['checks' => $checks, 'summary' => SystemRequirements::summary($checks)],
        ]);

        self::assertStringContainsString('system-requirements', $html);
        self::assertStringContainsString('pdo_mysql', $html);
        self::assertStringContainsString('var/cache', $html);
    }
}
