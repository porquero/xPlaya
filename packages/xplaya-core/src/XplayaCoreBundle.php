<?php

declare(strict_types=1);

namespace Xplaya\Core;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Xplaya\Core\DependencyInjection\CompilerPass\ConnectionIsolationPass;

/**
 * The base engine, shipped as its own Composer package so that "core is
 * untouchable" is a packaging fact rather than a team convention - see
 * docs/07 §2. A client instance requires this package and never edits it.
 */
final class XplayaCoreBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Runs last, once every bundle has had its say, so it sees the
        // final wiring rather than an in-progress one.
        $container->addCompilerPass(new ConnectionIsolationPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }
}
