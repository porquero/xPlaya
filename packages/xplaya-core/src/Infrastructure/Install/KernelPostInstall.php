<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Install;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpKernel\KernelInterface;
use Xplaya\Core\Access\Contract\PostInstallInterface;

/**
 * Boots the application again, now configured for production, and runs what
 * needs it. In the same process: shared hosting often forbids starting others.
 */
final class KernelPostInstall implements PostInstallInterface
{
    public function __construct(private readonly KernelInterface $kernel)
    {
    }

    public function run(array $env): array
    {
        foreach ($env as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv($name . '=' . $value);
        }

        // The first time an administrator opens the home page, show the first steps.
        $welcome = $this->kernel->getProjectDir() . '/var/setup-ia';
        if (is_dir($welcome) || @mkdir($welcome, 0755, true)) {
            @file_put_contents($welcome . '/onboarding-pending', '');
        }

        $help = \dirname(__DIR__, 2) . '/Resources/help/administracion.yaml';
        $steps = [
            'cache' => ['command' => 'cache:clear'],
            'help' => ['command' => 'xplaya:help:import', 'file' => $help],
            'assets' => ['command' => 'asset-map:compile'],
        ];

        $pending = [];
        try {
            $class = $this->kernel::class;
            $application = new Application(new $class('prod', false));
            $application->setAutoExit(false);
            $application->setCatchExceptions(false);
        } catch (\Throwable) {
            return array_keys($steps);
        }
        foreach ($steps as $code => $arguments) {
            try {
                if ($application->run(new ArrayInput($arguments), new NullOutput()) !== 0) {
                    $pending[] = $code;
                }
            } catch (\Throwable) {
                $pending[] = $code;
            }
        }

        return $pending;
    }
}
