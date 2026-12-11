<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle;

use Survos\Kit\AbstractSurvosBundle;
use Survos\Kit\SurvosKitBundle;
use Survos\LegislatorsBundle\Service\LegislatorDatabase;
use Survos\LegislatorsBundle\Service\LegislatorResolver;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

#[RequiredBundle(SurvosKitBundle::class)]
// Symfony\Component\HttpKernel\Bundle\Bundle <-- Flex auto-registration marker (see Survos\Kit\AbstractSurvosBundle)
final class SurvosLegislatorsBundle extends AbstractSurvosBundle
{
    protected string $extensionAlias = 'survos_legislators';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()->children()
            ->stringNode('data_dir')->defaultValue('%kernel.project_dir%/var/legislators')
                ->info('Where a remote uri is downloaded, and where congress.duckdb or congress.sqlite is read when uri is null.')->end()
            ->stringNode('uri')->defaultNull()
                ->info('congress.duckdb or congress.sqlite: a local path, or an https:// or hf://datasets/<org>/<name>/<file> URL downloaded once.')->end()
        ->end();
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::loadExtension($config, $container, $builder);
        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(LegislatorDatabase::class)
            ->arg('$dataDir', $config['data_dir'])
            ->arg('$uri', $config['uri']);
        $services->set(LegislatorResolver::class);
    }
}
