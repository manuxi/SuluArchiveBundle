<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use FOS\RestBundle\View\ViewHandlerInterface;
use Manuxi\SuluArchiveBundle\Content\DataMapper\ArchiveUnlocalizedDataMapper;
use Manuxi\SuluArchiveBundle\Content\Merger\ArchiveUnlocalizedFieldsMerger;
use Manuxi\SuluArchiveBundle\Content\Normalizer\ArchiveNormalizer;
use Manuxi\SuluArchiveBundle\Controller\Admin\ArchiveController;
use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use Manuxi\SuluArchiveBundle\ListBuilder\DoctrineListRepresentationFactory;
use Manuxi\SuluArchiveBundle\Service\ArchiveTypeSelect;
use Psr\Container\ContainerInterface;
use Sulu\Bundle\ActivityBundle\Application\Collector\DomainEventCollectorInterface;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FieldMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\TypedFormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\MetadataProviderInterface;
use Sulu\Bundle\AdminBundle\Metadata\MetadataProviderRegistry;
use Sulu\Bundle\MediaBundle\Media\Manager\MediaManagerInterface;
use Sulu\Bundle\TrashBundle\Application\TrashManager\TrashManagerInterface;
use Sulu\Component\Localization\Localization;
use Sulu\Component\Rest\ListBuilder\Doctrine\DoctrineListBuilderFactoryInterface;
use Sulu\Component\Rest\ListBuilder\Metadata\FieldDescriptorFactoryInterface;
use Sulu\Component\Rest\RestHelperInterface;
use Sulu\Component\Security\Authorization\SecurityCheckerInterface;
use Sulu\Component\Webspace\Manager\WebspaceCollection;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Component\Webspace\Webspace;
use Sulu\Content\Application\ContentAggregator\ContentAggregator;
use Sulu\Content\Application\ContentCopier\ContentCopier;
use Sulu\Content\Application\ContentDataMapper\ContentDataMapper;
use Sulu\Content\Application\ContentDataMapper\DataMapper\RoutableDataMapper;
use Sulu\Content\Application\ContentDataMapper\DataMapper\TemplateDataMapper;
use Sulu\Content\Application\ContentDataMapper\DataMapper\WebspaceDataMapper;
use Sulu\Content\Application\ContentManager\ContentManager;
use Sulu\Content\Application\ContentManager\ContentManagerInterface;
use Sulu\Content\Application\ContentMerger\ContentMerger;
use Sulu\Content\Application\ContentMerger\Merger\RoutableMerger;
use Sulu\Content\Application\ContentMerger\Merger\TemplateMerger;
use Sulu\Content\Application\ContentMerger\Merger\WebspaceMerger;
use Sulu\Content\Application\ContentMerger\Merger\WorkflowMerger;
use Sulu\Content\Application\ContentMetadataInspector\ContentMetadataInspector;
use Sulu\Content\Application\ContentNormalizer\ContentNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\AuditableNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\AuthorNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\DimensionContentNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\ExcerptNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\LinkNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\RoutableNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\SeoNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\ShadowNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\TaxonomyNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\TemplateNormalizer;
use Sulu\Content\Application\ContentNormalizer\Normalizer\WorkflowNormalizer;
use Sulu\Content\Application\ContentPersister\ContentPersister;
use Sulu\Content\Application\ContentWorkflow\ContentWorkflowInterface;
use Sulu\Content\Application\DimensionContentCollectionFactory\DimensionContentCollectionFactory;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Route\Infrastructure\Doctrine\EventListener\RouteChangedUpdater;
use Sulu\Route\Infrastructure\Doctrine\Repository\RouteRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * copy_locale and restore of the admin controller with the content services and
 * the route handling of Sulu, writing into the database.
 */
class CopyAndRestoreTest extends SqliteArchiveTestCase
{
    private const UUID = '0192f0a0-0000-7000-8000-000000000001';

    private ContentManagerInterface $contentManager;

    /** field type of the url in the templates */
    private string $urlType = 'route';

    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager->getEventManager()->addEventListener(
            [Events::preUpdate, Events::prePersist, Events::postFlush, Events::onClear],
            new RouteChangedUpdater(),
        );
        $this->contentManager = $this->createContentManager();
    }

    public function testCopiesContentAndUrlIntoEveryTargetLocale(): void
    {
        $this->createSourceArchive(['url' => '/archive/minutes']);

        $this->copyLocale('en,fr');

        $this->assertSame(
            [
                'de' => ['Minutes', '/archive/minutes'],
                'en' => ['Minutes', '/archive/minutes'],
                'fr' => ['Minutes', '/archive/minutes'],
            ],
            $this->draftContents()
        );
    }

    public function testCopiesArchiveWithoutUrl(): void
    {
        // e.g. migrated archives: the content has no route
        $this->createSourceArchive([]);

        $this->copyLocale('en');

        $this->assertSame(['de' => ['Minutes', null], 'en' => ['Minutes', null]], $this->draftContents());
    }

    public function testCopiesArchiveWithAnEmptyUrl(): void
    {
        // old data: an empty url in the template data and no route
        $this->createSourceArchive([]);
        foreach ($this->findArchive()->getDimensionContents() as $dimensionContent) {
            if ('de' === $dimensionContent->getLocale()) {
                $dimensionContent->setTemplateData(['url' => ''] + $dimensionContent->getTemplateData());
            }
        }
        $this->flushAndClear();

        $this->copyLocale('en');

        $this->assertSame(['de' => ['Minutes', null], 'en' => ['Minutes', null]], $this->draftContents());
    }

    public function testCopyDoesNotTakeOverTheWebspaceOfTheSource(): void
    {
        $this->createSourceArchive(['url' => '/archive/minutes', 'mainWebspace' => 'german']);
        $this->write('en', ['title' => 'Own', 'url' => '/archive/own', 'mainWebspace' => 'other']);

        // 'german' has neither en nor fr: Sulu 3.0.3 rejects it for these locales
        $this->copyLocale('en,fr');

        // the existing translation keeps its main webspace, the new one gets the default of Sulu
        $this->assertSame(['de' => 'german', 'en' => 'other', 'fr' => 'first'], $this->draftWebspaces());
    }

    public function testTargetKeepsItsUrlIfTheSourceHasNone(): void
    {
        $this->createSourceArchive([]);
        $this->write('en', ['title' => 'Own', 'url' => '/archive/own']);

        $this->copyLocale('en');

        $this->assertSame(['Minutes', '/archive/own'], $this->draftContents()['en']);
    }

    public function testCopiesPageTreeRouteWithoutParentPage(): void
    {
        if (!\method_exists(RoutableNormalizer::class, 'resolveRouteFieldUrl')) {
            $this->markTestSkipped('This Sulu version does not build the url from the route.');
        }

        $this->createSourceArchive(['url' => '/archive/minutes']);
        // e.g. a template of the project with a page tree route and data migrated from Sulu 2:
        // the url of a route without parent page normalizes to null
        $this->urlType = 'page_tree_route';

        $this->copyLocale('en');

        $this->assertSame(['Minutes', null], $this->draftContents()['en']);
    }

    public function testRestoresAVersion(): void
    {
        $this->createSourceArchive(['url' => '/archive/minutes']);
        // as Sulu writes a version when publishing: without the url
        $archive = $this->findArchive();
        $this->contentManager->copy(
            $archive,
            ['locale' => 'de', 'stage' => DimensionContentInterface::STAGE_DRAFT],
            $archive,
            ['locale' => 'de', 'stage' => DimensionContentInterface::STAGE_DRAFT, 'version' => 1_700_000_000],
            ['ignoredAttributes' => ['url']]
        );
        $this->flushAndClear();
        $this->write('de', ['title' => 'Changed']);

        $this->trigger(['action' => 'restore', 'locale' => 'de', 'version' => '1700000000']);

        $this->assertSame(['de' => ['Minutes', '/archive/minutes']], $this->draftContents());
    }

    /**
     * @param array<string, string> $data
     */
    private function write(string $locale, array $data): void
    {
        $this->contentManager->persist(
            $this->findArchive(),
            ['template' => 'archive'] + $data,
            ['locale' => $locale, 'stage' => DimensionContentInterface::STAGE_DRAFT]
        );
        $this->flushAndClear();
    }

    private function findArchive(): Archive
    {
        $archive = $this->archiveRepository->findByUuid(self::UUID);
        $this->assertInstanceOf(Archive::class, $archive);

        return $archive;
    }

    /**
     * @param array<string, string> $data
     */
    private function createSourceArchive(array $data): void
    {
        $archive = new Archive(self::UUID);
        $this->entityManager->persist($archive);
        $this->contentManager->persist(
            $archive,
            ['template' => 'archive', 'title' => 'Minutes'] + $data,
            ['locale' => 'de', 'stage' => DimensionContentInterface::STAGE_DRAFT]
        );
        $this->flushAndClear();
    }

    private function copyLocale(string $dest): void
    {
        $this->trigger(['action' => 'copy_locale', 'locale' => 'de', 'src' => 'de', 'dest' => $dest]);
    }

    /**
     * @param array<string, string> $query
     */
    private function trigger(array $query): void
    {
        $viewHandler = $this->createStub(ViewHandlerInterface::class);
        $viewHandler->method('handle')->willReturn(new Response());

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($this->archiveRepository);
        $entityManager->method('flush')->willReturnCallback(function (): void {
            $this->entityManager->flush();
        });

        $controller = new ArchiveController(
            $viewHandler,
            $this->createStub(TokenStorageInterface::class),
            $this->createStub(FieldDescriptorFactoryInterface::class),
            $this->createStub(DoctrineListBuilderFactoryInterface::class),
            $this->createStub(RestHelperInterface::class),
            $this->contentManager,
            $entityManager,
            $this->createStub(DoctrineListRepresentationFactory::class),
            $this->createStub(DomainEventCollectorInterface::class),
            $this->createStub(TrashManagerInterface::class),
            $this->createStub(ContentWorkflowInterface::class),
            $this->createStub(SecurityCheckerInterface::class),
        );

        $controller->postTriggerAction(new Request($query), self::UUID);
        $this->entityManager->clear();
    }

    /**
     * @return array<string, string|null> main webspace by locale
     */
    private function draftWebspaces(): array
    {
        $webspaces = [];
        foreach ($this->findArchive()->getDimensionContents() as $dimensionContent) {
            if (null !== $dimensionContent->getLocale()
                && DimensionContentInterface::STAGE_DRAFT === $dimensionContent->getStage()
                && DimensionContentInterface::CURRENT_VERSION === $dimensionContent->getVersion()
            ) {
                $webspaces[$dimensionContent->getLocale()] = $dimensionContent->getMainWebspace();
            }
        }
        \ksort($webspaces);

        return $webspaces;
    }

    private function createWebspaceManager(): WebspaceManagerInterface
    {
        $webspaces = [];
        foreach (['first' => ['de', 'en', 'fr'], 'german' => ['de'], 'other' => ['de', 'en', 'fr']] as $key => $locales) {
            $webspace = new Webspace();
            $webspace->setKey($key);
            $webspace->setLocalizations(\array_map(static fn (string $locale) => new Localization($locale), $locales));
            $webspaces[$key] = $webspace;
        }

        $webspaceManager = $this->createStub(WebspaceManagerInterface::class);
        $webspaceManager->method('getWebspaceCollection')->willReturn(new WebspaceCollection($webspaces));
        $webspaceManager->method('findWebspaceByKey')->willReturnCallback(
            static fn (?string $key): ?Webspace => $webspaces[$key] ?? null
        );

        return $webspaceManager;
    }

    /**
     * @return array<string, array{string|null, string|null}> title and url by locale
     */
    private function draftContents(): array
    {
        $contents = [];
        $rows = $this->entityManager->getRepository(ArchiveDimensionContent::class)
            ->findBy(['stage' => DimensionContentInterface::STAGE_DRAFT, 'version' => DimensionContentInterface::CURRENT_VERSION]);
        foreach ($rows as $row) {
            if (null !== $row->getLocale()) {
                $route = $row->getRoute();
                if (null !== $route) {
                    $this->assertSame([self::UUID, $row->getLocale()], [$route->getResourceId(), $route->getLocale()]);
                }
                $contents[$row->getLocale()] = [$row->getTitle(), $route?->getSlug()];
            }
        }
        \ksort($contents);

        return $contents;
    }

    private function createContentManager(): ContentManagerInterface
    {
        $metadataProviderRegistry = $this->createMetadataProviderRegistry();
        $propertyAccessor = PropertyAccess::createPropertyAccessor();

        $merger = new ContentMerger(
            [new TemplateMerger(), new RoutableMerger(), new WorkflowMerger(), new WebspaceMerger(), new ArchiveUnlocalizedFieldsMerger()],
            $propertyAccessor
        );
        $aggregator = new ContentAggregator($merger);
        $persister = new ContentPersister(
            new DimensionContentCollectionFactory(
                new ContentMetadataInspector($this->entityManager),
                new ContentDataMapper([
                    new ArchiveUnlocalizedDataMapper($this->entityManager),
                    new TemplateDataMapper($metadataProviderRegistry),
                    new RoutableDataMapper(new RouteRepository($this->entityManager), $metadataProviderRegistry),
                    new WebspaceDataMapper($this->createWebspaceManager()),
                ]),
                $propertyAccessor
            ),
            $merger
        );
        $translator = $this->createStub(TranslatorInterface::class);
        $normalizer = new ContentNormalizer([
            new AuditableNormalizer(),
            new AuthorNormalizer(),
            new DimensionContentNormalizer(),
            new ExcerptNormalizer(),
            new LinkNormalizer(),
            new SeoNormalizer(),
            new ShadowNormalizer(),
            new TaxonomyNormalizer(),
            new TemplateNormalizer(),
            new WorkflowNormalizer(),
            new RoutableNormalizer($metadataProviderRegistry),
            new ArchiveNormalizer(
                $translator,
                new ArchiveTypeSelect($translator),
                $this->createStub(MediaManagerInterface::class),
            ),
        ]);

        return new ContentManager(
            $aggregator,
            $persister,
            $normalizer,
            new ContentCopier($aggregator, $merger, $persister, $normalizer),
            $this->createStub(ContentWorkflowInterface::class),
        );
    }

    /**
     * The two properties of the archive templates that matter here.
     */
    private function createMetadataProviderRegistry(): MetadataProviderRegistry
    {
        $metadataProvider = $this->createStub(MetadataProviderInterface::class);
        $metadataProvider->method('getMetadata')->willReturnCallback(function (): TypedFormMetadata {
            $form = new FormMetadata();
            foreach (['title' => 'text_line', 'url' => $this->urlType] as $name => $type) {
                $field = new FieldMetadata($name);
                $field->setType($type);
                $field->setMultilingual(true);
                $form->addItem($field);
            }

            $typedMetadata = new TypedFormMetadata();
            $typedMetadata->addForm('archive', $form);
            $typedMetadata->setDefaultType('archive');

            return $typedMetadata;
        });
        $providers = $this->createStub(ContainerInterface::class);
        $providers->method('has')->willReturn(true);
        $providers->method('get')->willReturn($metadataProvider);

        return new MetadataProviderRegistry($providers);
    }
}
