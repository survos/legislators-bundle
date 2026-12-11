<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\Kit\SurvosKitBundle;
use Survos\LegislatorsBundle\Service\LegislatorDatabase;
use Survos\LegislatorsBundle\Service\LegislatorResolver;
use Survos\LegislatorsBundle\SurvosLegislatorsBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/** A kernel with no survos_legislators configuration must boot and expose the public services. */
final class BundleBootTest extends TestCase
{
    public function testBootsWithoutConfiguration(): void
    {
        $kernel = new class('test', true) extends Kernel {
            use MicroKernelTrait;

            public function registerBundles(): iterable
            {
                return [new FrameworkBundle(), new SurvosKitBundle(), new SurvosLegislatorsBundle()];
            }

            public function getProjectDir(): string
            {
                return sys_get_temp_dir().'/legislators-bundle-boot';
            }

            protected function configureContainer(ContainerConfigurator $container): void
            {
                $container->extension('framework', ['test' => true, 'secret' => 'test', 'http_method_override' => false]);
            }
        };
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(LegislatorResolver::class, $container->get(LegislatorResolver::class));
        self::assertStringEndsWith('/var/legislators/congress.duckdb', $container->get(LegislatorDatabase::class)->localPath());
        $kernel->shutdown();
    }
}
