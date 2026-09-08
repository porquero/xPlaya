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
                ->arrayNode('available_locales')
                    ->info('Locales the language switcher offers (docs/27) - a label with any other locale value is simply never reachable from the UI selector, though it can still be read directly via LabelResolverInterface.')
                    ->scalarPrototype()->end()
                    ->defaultValue(['es_ES', 'en_US'])
                ->end()
                ->scalarNode('table_prefix')
                    ->defaultValue('xplaya_')
                    ->info(
                        'Prefijo de TODAS las tablas del motor. Se decide al instalar y no se '
                        . 'cambia despues: cambiarlo no renombra nada, deja al motor consultando '
                        . 'tablas que no existen. Cadena vacia = sin prefijo (docs/11 §5).'
                    )
                ->end()
            ->end();

        return $treeBuilder;
    }
}
