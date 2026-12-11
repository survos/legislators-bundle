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
                ->info('Where a remote duckdb_uri is cached as congress.duckdb, and where it is read when duckdb_uri is null.')->end()
            ->stringNode('duckdb_uri')->defaultNull()
                ->info('Local path, or s3://, https:// or hf:// location of congress.duckdb (built by bench: tools/embedded-catalog/congress).')->end()
            ->booleanNode('duckdb_cache')->defaultTrue()
                ->info('Copy a remote duckdb_uri into data_dir once and read it locally; false queries it in place.')->end()
        ->end();
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::loadExtension($config, $container, $builder);
        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(LegislatorDatabase::class)
            ->arg('$dataDir', $config['data_dir'])
            ->arg('$uri', $config['duckdb_uri'])
            ->arg('$cache', $config['duckdb_cache']);
        $services->set(LegislatorResolver::class);
    }
}
