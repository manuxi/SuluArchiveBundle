<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Integration;

use CmsIg\Seal\Engine;
use CmsIg\Seal\EngineInterface;
use CmsIg\Seal\Reindex\ReindexConfig;
use CmsIg\Seal\Schema\Schema;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\PublishedEvent;
use Manuxi\SuluArchiveBundle\Search\ArchiveSearchListener;
use Manuxi\SuluArchiveBundle\Search\ArchiveWebsiteSearchProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Sulu\Bundle\WebsiteBundle\Resolver\TemplateAttributeResolverInterface;
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Component\Webspace\Manager\WebspaceCollection;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Component\Webspace\Webspace;
use Sulu\Search\UserInterface\Controller\Website\SearchController;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Searches the archive documents with the website search controller and the website
 * index schema of Sulu, which only return documents of the current webspace.
 */
class WebsiteSearchTest extends SqliteArchiveTestCase
{
    private EngineInterface $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $packageDirectory = \dirname((string) (new \ReflectionClass(SearchController::class))->getFileName(), 5);
        $this->engine = new Engine(
            new InMemorySearchAdapter(),
            new Schema(['website' => require $packageDirectory . '/config/schemas/website.php']),
        );

        $this->createArchive('minutes', ['de' => 'Protokoll', 'en' => 'Protokoll EN'], published: ['de', 'en']);
        $this->flushAndClear();
    }

    /**
     * @return array<string, array{string, string, string[]}>
     */
    public static function searchProvider(): array
    {
        return [
            'webspace with both locales, de' => ['international', 'de', ['minutes']],
            'webspace with both locales, en' => ['international', 'en', ['minutes']],
            'webspace with one locale, de' => ['german', 'de', ['minutes']],
            'webspace without the locale' => ['german', 'en', []],
        ];
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('searchProvider')]
    public function testReindexedArchivesAreFoundInTheWebspacesOfTheirLocale(string $webspace, string $locale, array $expected): void
    {
        $provider = new ArchiveWebsiteSearchProvider(
            $this->archiveRepository,
            $this->createWebspaceManager(),
            $this->contentAggregator
        );
        foreach ($provider->provide(ReindexConfig::create()) as $document) {
            $this->engine->saveDocument('website', $document);
        }

        $this->assertSame($expected, $this->search($webspace, $locale, 'Protokoll'));
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('searchProvider')]
    public function testPublishedArchivesAreFoundInTheWebspacesOfTheirLocale(string $webspace, string $locale, array $expected): void
    {
        // the listener also writes the admin index, which is not searched here
        $engine = $this->createStub(EngineInterface::class);
        $engine->method('saveDocument')->willReturnCallback(function (string $index, array $document): void {
            if ('website' === $index) {
                $this->engine->saveDocument($index, $document);
            }
        });

        $archive = $this->archiveRepository->findByUuid('minutes');
        $this->assertNotNull($archive);
        (new ArchiveSearchListener($engine, $this->createWebspaceManager(), $this->contentAggregator))
            ->onPublished(new PublishedEvent($archive));

        $this->assertSame($expected, $this->search($webspace, $locale, 'Protokoll'));
    }

    /**
     * @return array<string, array{string|null, array<string, string[]>}>
     */
    public static function mainWebspaceProvider(): array
    {
        return [
            'only in its main webspace' => ['german', ['international' => [], 'german' => ['report']]],
            'old data without main webspace in every webspace with the locale' => [
                null,
                ['international' => ['report'], 'german' => ['report']],
            ],
        ];
    }

    /**
     * @param array<string, string[]> $expected
     */
    #[DataProvider('mainWebspaceProvider')]
    public function testArchivesAreFoundInTheirMainWebspace(?string $mainWebspace, array $expected): void
    {
        $archive = $this->createArchive('report', ['de' => 'Bericht'], published: ['de']);
        foreach ($archive->getDimensionContents() as $dimensionContent) {
            if ('de' === $dimensionContent->getLocale()) {
                $dimensionContent->setMainWebspace($mainWebspace);
            }
        }
        $this->flushAndClear();

        $provider = new ArchiveWebsiteSearchProvider(
            $this->archiveRepository,
            $this->createWebspaceManager(),
            $this->contentAggregator
        );
        foreach ($provider->provide(ReindexConfig::create()) as $document) {
            $this->engine->saveDocument('website', $document);
        }

        $this->assertSame($expected, [
            'international' => $this->search('international', 'de', 'Bericht'),
            'german' => $this->search('german', 'de', 'Bericht'),
        ]);
    }

    /**
     * @return string[] ids of the archives the website search shows
     */
    private function search(string $webspaceKey, string $locale, string $query): array
    {
        $webspace = $this->createWebspaceManager()->getWebspaceCollection()->getWebspace($webspaceKey);
        $this->assertNotNull($webspace);
        $webspace->addTemplate('search', 'search');

        $requestAnalyzer = $this->createStub(RequestAnalyzerInterface::class);
        $requestAnalyzer->method('getWebspace')->willReturn($webspace);
        $requestAnalyzer->method('getCurrentLocalization')->willReturn(new Localization($locale));

        $templateAttributeResolver = $this->createStub(TemplateAttributeResolverInterface::class);
        $templateAttributeResolver->method('resolve')->willReturnArgument(0);

        $controller = new SearchController(
            $this->engine,
            $requestAnalyzer,
            new Environment(new ArrayLoader(['search.html.twig' => '{% for hit in hits %}{{ hit.resourceId }} {% endfor %}'])),
            $templateAttributeResolver,
        );

        $response = $controller->queryAction(new Request(['q' => $query]));

        return \preg_split('/\s+/', (string) $response->getContent(), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function createWebspaceManager(): WebspaceManagerInterface
    {
        $webspaces = [];
        foreach (['international' => ['de', 'en'], 'german' => ['de']] as $key => $locales) {
            $webspace = new Webspace();
            $webspace->setKey($key);
            $webspace->setLocalizations(\array_map(static fn (string $locale) => new Localization($locale), $locales));
            $webspaces[$key] = $webspace;
        }

        $webspaceManager = $this->createStub(WebspaceManagerInterface::class);
        $webspaceManager->method('getWebspaceCollection')->willReturn(new WebspaceCollection($webspaces));

        return $webspaceManager;
    }
}
