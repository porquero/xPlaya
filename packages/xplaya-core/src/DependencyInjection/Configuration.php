<?php

declare(strict_types=1);

namespace Xplaya\Core\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Per-instance configuration of the engine (config/packages/xplaya_core.yaml
 * in each client's app). Kept deliberately small: anything that varies per
 * client belongs in their own bundle or in the database, not here.
 */
final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('xplaya_core');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('default_locale')
                    ->defaultValue('es_ES')
                    ->info('Locale used to resolve entity/field labels when the request carries none.')
                ->end()
            ->end();

        return $treeBuilder;
    }
}
