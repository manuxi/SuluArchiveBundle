<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Unit\DependencyInjection;

use Manuxi\SuluArchiveBundle\DependencyInjection\Configuration;
use Manuxi\SuluArchiveBundle\DependencyInjection\SuluArchiveExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\FrameworkExtension;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class SuluArchiveExtensionTest extends TestCase
{
    public function testPrependDoesNotOverrideTheProjectsDefaultLocale(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new FrameworkExtension());
        $container->loadFromExtension('framework', ['default_locale' => 'de']);

        (new SuluArchiveExtension())->prepend($container);

        $frameworkConfigs = $container->getExtensionConfig('framework');
        foreach ($frameworkConfigs as $frameworkConfig) {
            if (\array_key_exists('default_locale', $frameworkConfig)) {
                $this->assertSame('de', $frameworkConfig['default_locale']);
            }
        }

        // prepended configs come first, the project's config last (and wins)
        $this->assertSame(['default_locale' => 'de'], \end($frameworkConfigs));
        $this->assertStringEndsWith('/../Resources/translations/', $frameworkConfigs[0]['translator']['paths'][0]);
    }

    public function testRouteSchemaOptionIsNoLongerAParameter(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', []);
        $container->setParameter('kernel.debug', false);

        (new SuluArchiveExtension())->load([[]], $container);

        $this->assertFalse($container->hasParameter('sulu_archive.routing.route_schema'));
        $this->assertTrue($container->hasDefinition('sulu_archive.preview_object_provider'));
    }

    public function testBothSearchProvidersAreRegisteredForReindexing(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', []);
        $container->setParameter('kernel.debug', false);

        (new SuluArchiveExtension())->load([[]], $container);

        foreach (['sulu_archive.search.admin_provider', 'sulu_archive.search.website_provider'] as $serviceId) {
            $this->assertTrue(
                $container->getDefinition($serviceId)->hasTag('cmsig_seal.reindex_provider'),
                $serviceId . ' is not tagged as reindex provider'
            );
        }
    }

    public function testRouteSchemaOptionIsStillAcceptedButDeprecated(): void
    {
        $deprecations = [];
        \set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $config = (new Processor())->processConfiguration(
                new Configuration(),
                [['routing' => ['route_schema' => '/archive/{object.getTitle()}']]]
            );
        } finally {
            \restore_error_handler();
        }

        $this->assertArrayHasKey('types', $config);
        $this->assertCount(1, $deprecations);
        $this->assertStringContainsString('has no effect', $deprecations[0]);
    }
}
