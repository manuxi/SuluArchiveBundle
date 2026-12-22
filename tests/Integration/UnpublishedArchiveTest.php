<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Integration;

use Manuxi\SuluArchiveBundle\Controller\Website\ArchiveController;
use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use Manuxi\SuluArchiveBundle\Link\LinkProvider;
use Manuxi\SuluArchiveBundle\Routing\ArchiveRouteDefaultsProvider;
use Manuxi\SuluArchiveBundle\Twig\ArchiveTwigExtension;
use Psr\Container\ContainerInterface;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\TemplateMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\TypedFormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\MetadataProviderInterface;
use Sulu\Bundle\AdminBundle\Metadata\MetadataProviderRegistry;
use Sulu\Bundle\HttpCacheBundle\CacheLifetime\CacheLifetimeResolverInterface;
use Sulu\Bundle\WebsiteBundle\Resolver\TemplateAttributeResolverInterface;
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Content\Application\ContentResolver\ContentResolverInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Route\Domain\Model\Route;
use Sulu\Route\Domain\Repository\RouteRepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * A never published archive must not be delivered: 404 on its URL, no output
 * in the Twig functions and links, and no exception (HTTP 500).
 */
class UnpublishedArchiveTest extends SqliteArchiveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createArchive('never-published', ['de' => 'Entwurf']);
        $this->createArchive('published', ['de' => 'Online'], published: ['de']);
        $this->createArchive('unpublished', ['de' => 'Zurückgezogen'], unpublished: ['de']);
        $this->flushAndClear();
    }

    public function testRouteOfNeverPublishedArchiveAnswers404(): void
    {
        $provider = $this->createRouteDefaultsProvider();

        $this->expectException(NotFoundHttpException::class);
        $provider->getDefaults(new Route(Archive::RESOURCE_KEY, 'never-published', 'de', '/entwurf'));
    }

    public function testRouteOfUnpublishedArchiveAnswers404(): void
    {
        $provider = $this->createRouteDefaultsProvider();

        $this->expectException(NotFoundHttpException::class);
        $provider->getDefaults(new Route(Archive::RESOURCE_KEY, 'unpublished', 'de', '/zurueckgezogen'));
    }

    public function testRouteOfPublishedArchiveDeliversTheLiveContent(): void
    {
        $defaults = $this->createRouteDefaultsProvider()->getDefaults(
            new Route(Archive::RESOURCE_KEY, 'published', 'de', '/online')
        );

        $this->assertInstanceOf(ArchiveDimensionContent::class, $defaults['object']);
        $this->assertSame(DimensionContentInterface::STAGE_LIVE, $defaults['object']->getStage());
        $this->assertSame('Online', $defaults['object']->getTitle());
        $this->assertSame('@SuluArchive/archive', $defaults['view']);
    }

    public function testWebsiteControllerDoesNotFallBackToTheDraft(): void
    {
        $archive = $this->archiveRepository->findByUuid('never-published');
        $this->assertNotNull($archive);

        // an object without title makes the controller look into the collection itself
        $object = new ArchiveDimensionContent($archive);
        $object->setLocale('de');
        $object->setStage(DimensionContentInterface::STAGE_LIVE);

        $request = new Request();
        $request->setLocale('de');
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $controller = new ArchiveController(
            new Environment(new ArrayLoader(['@SuluArchive/archive.html.twig' => '{{ archive.title }}'])),
            $this->createStub(TemplateAttributeResolverInterface::class),
            $this->createStub(RouteRepositoryInterface::class),
            $this->createStub(WebspaceManagerInterface::class),
            $requestStack,
        );

        $this->expectException(NotFoundHttpException::class);
        $controller->indexAction($object);
    }

    public function testResolveArchiveReturnsNullForNeverPublishedArchive(): void
    {
        $extension = $this->createTwigExtension();

        $this->assertNull($extension->resolveArchive('never-published', [], 'de'));
        $this->assertNull($extension->resolveArchive('unpublished', [], 'de'));
        $this->assertSame(['title' => 'Online'], $extension->resolveArchive('published', [], 'de'));
    }

    public function testLinkProviderSkipsNeverPublishedArchivesAndMarksLiveOnesAsPublished(): void
    {
        $provider = $this->createLinkProvider();

        $items = \iterator_to_array($provider->preload(['never-published', 'published', 'unpublished'], 'de', true), false);

        $this->assertCount(1, $items);
        $this->assertSame('published', $items[0]->getId());
        $this->assertTrue($items[0]->isPublished());
    }

    public function testLinkProviderMarksDraftsByTheirLiveVersion(): void
    {
        // the editor validates links on the draft stage
        $provider = $this->createLinkProvider();

        $items = [];
        foreach ($provider->preload(['never-published', 'published', 'unpublished'], 'de', false) as $item) {
            $items[$item->getId()] = $item->isPublished();
        }

        $this->assertSame(['never-published' => false, 'published' => true, 'unpublished' => false], $items);
    }

    private function createRouteDefaultsProvider(): ArchiveRouteDefaultsProvider
    {
        $formMetadata = new FormMetadata();
        $formMetadata->setTemplate(new TemplateMetadata(
            'Manuxi\SuluArchiveBundle\Controller\Website\ArchiveController::indexAction',
            '@SuluArchive/archive'
        ));
        $typedMetadata = new TypedFormMetadata();
        $typedMetadata->addForm('archive', $formMetadata);

        $formMetadataProvider = $this->createStub(MetadataProviderInterface::class);
        $formMetadataProvider->method('getMetadata')->willReturn($typedMetadata);

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturn($formMetadataProvider);

        return new ArchiveRouteDefaultsProvider(
            $this->entityManager,
            $this->contentAggregator,
            new MetadataProviderRegistry($container),
            $this->createStub(CacheLifetimeResolverInterface::class),
        );
    }

    private function createTwigExtension(): ArchiveTwigExtension
    {
        $contentResolver = $this->createStub(ContentResolverInterface::class);
        $contentResolver->method('resolve')->willReturnCallback(
            static fn (ArchiveDimensionContent $dimensionContent): array => ['title' => $dimensionContent->getTitle()]
        );

        $requestAnalyzer = $this->createStub(RequestAnalyzerInterface::class);
        $requestAnalyzer->method('getCurrentLocalization')->willReturn(new Localization('de'));

        $entityManager = $this->createStub(\Doctrine\ORM\EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($this->archiveRepository);

        return new ArchiveTwigExtension($entityManager, $this->contentAggregator, $contentResolver, $requestAnalyzer);
    }

    private function createLinkProvider(): LinkProvider
    {
        return new LinkProvider(
            $this->contentAggregator,
            $this->archiveRepository,
            $this->createStub(TranslatorInterface::class),
        );
    }
}
