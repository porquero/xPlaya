<?php

declare(strict_types=1);

namespace Xplaya\Core\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Xplaya\Core\Schema\EntityDefinition;
use Xplaya\Core\Schema\EntityRegistry;

final class XplayaCoreExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('xplaya_core.default_locale', $config['default_locale']);
        $container->setParameter('xplaya_core.available_locales', $config['available_locales']);
        $container->setParameter('xplaya_core.table_prefix', $config['table_prefix']);

        (new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config')))
            ->load('services.yaml');

        // Any EntityDefinition registered as a service - here, or in a
        // client's own bundle - is tagged automatically and ends up in
        // EntityRegistry. Adding an entity is dropping in one class; no
        // core file is edited, no tag is written by hand. See docs/07 §3.1.
        $container->registerForAutoconfiguration(EntityDefinition::class)
            ->addTag('xplaya.entity');
    }

    public function getAlias(): string
    {
        return 'xplaya_core';
    }
}
