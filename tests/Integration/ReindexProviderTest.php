<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Integration;

use CmsIg\Seal\EngineInterface;
use CmsIg\Seal\Reindex\ReindexConfig;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\ModifiedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\PublishedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\RemovedEvent;
use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Search\ArchiveAdminSearchProvider;
use Manuxi\SuluArchiveBundle\Search\ArchiveSearchListener;
use Manuxi\SuluArchiveBundle\Search\ArchiveWebsiteSearchProvider;
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Manager\WebspaceCollection;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Component\Webspace\Webspace;
use Sulu\Content\Domain\Model\DimensionContentInterface;

/**
 * `cmsig:seal:reindex` must not stop at never published archives or incomplete
 * (migrated) data, and must write the same document ids as saving an archive.
 */
class ReindexProviderTest extends SqliteArchiveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createArchive('never-published', ['de' => 'Entwurf']);
        $this->createArchive('published', ['de' => 'Online', 'en' => 'Online EN'], published: ['de']);
        $this->createArchive('unpublished', ['de' => 'Zurückgezogen'], unpublished: ['de']);

        // incomplete data, e.g. from a migration of old archive rows
        $this->entityManager->persist(new Archive('without-rows'));
        $onlyUnlocalized = new Archive('only-unlocalized');
        $this->entityManager->persist($onlyUnlocalized);
        $this->addRow($onlyUnlocalized, DimensionContentInterface::STAGE_DRAFT, null, null);
        $this->addRow($onlyUnlocalized, DimensionContentInterface::STAGE_LIVE, null, null);
        $withoutTitle = new Archive('without-title');
        $this->entityManager->persist($withoutTitle);
        $this->addRow($withoutTitle, DimensionContentInterface::STAGE_DRAFT, null, null);
        $this->addRow($withoutTitle, DimensionContentInterface::STAGE_DRAFT, 'de', null);
        $this->addRow($withoutTitle, DimensionContentInterface::STAGE_LIVE, null, null);
        $this->addRow($withoutTitle, DimensionContentInterface::STAGE_LIVE, 'de', null);

        $this->flushAndClear();
    }

    public function testAdminReindexContainsEveryArchiveWithDraftContent(): void
    {
        $documents = $this->provide(new ArchiveAdminSearchProvider(
            $this->archiveRepository,
            $this->createWebspaceManager(),
            $this->contentAggregator
        ));

        $this->assertEqualsCanonicalizing([
            'archive-never-published-de',
            'archive-published-de',
            'archive-published-en',
            'archive-unpublished-de',
        ], \array_keys($documents));
        $this->assertSame('Online EN', $documents['archive-published-en']['title']);
        $this->assertSame('1', $documents['archive-published-de']['published']);
        $this->assertSame('0', $documents['archive-never-published-de']['published']);
        $this->assertSame(Archive::SECURITY_CONTEXT, $documents['archive-published-de']['securityContext']);
    }

    public function testWebsiteReindexContainsOnlyPublishedLocales(): void
    {
        $documents = $this->provide(new ArchiveWebsiteSearchProvider(
            $this->archiveRepository,
            $this->createWebspaceManager(),
            $this->contentAggregator
        ));

        $this->assertSame(['archive-published-de'], \array_keys($documents));
        $this->assertSame('Online', $documents['archive-published-de']['title']);
        $this->assertSame('published', $documents['archive-published-de']['resourceId']);
    }

    public function testPartialReindexOnlyProvidesTheGivenIdentifiers(): void
    {
        $provider = new ArchiveAdminSearchProvider(
            $this->archiveRepository,
            $this->createWebspaceManager(),
            $this->contentAggregator
        );

        $documents = $this->provide(
            $provider,
            ReindexConfig::create()->withIdentifiers(['archive-published-en', 'archive-without-rows-de'])
        );

        $this->assertSame(['archive-published-en'], \array_keys($documents));
    }

    public function testReindexAndSavingWriteTheSameDocuments(): void
    {
        $saved = [];
        $deleted = [];
        $engine = $this->createStub(EngineInterface::class);
        $engine->method('saveDocument')->willReturnCallback(
            static function (string $index, array $document) use (&$saved): void {
                $saved[$index][$document['id']] = $document;
            }
        );
        $engine->method('deleteDocument')->willReturnCallback(
            static function (string $index, string $id) use (&$deleted): void {
                $deleted[] = $index . ' ' . $id;
            }
        );
        $listener = new ArchiveSearchListener($engine, $this->createWebspaceManager(), $this->contentAggregator);

        $archive = $this->archiveRepository->findByUuid('published');
        $this->assertNotNull($archive);
        $listener->onCreatedOrModified(new ModifiedEvent($archive));
        $savedAdmin = $saved['admin'];
        $listener->onPublished(new PublishedEvent($archive));

        $admin = $this->provide(new ArchiveAdminSearchProvider(
            $this->archiveRepository,
            $this->createWebspaceManager(),
            $this->contentAggregator
        ));
        $website = $this->provide(new ArchiveWebsiteSearchProvider(
            $this->archiveRepository,
            $this->createWebspaceManager(),
            $this->contentAggregator
        ));

        $this->assertSame($savedAdmin['archive-published-de'], $admin['archive-published-de']);
        $this->assertSame($savedAdmin['archive-published-en'], $admin['archive-published-en']);
        $this->assertSame($saved['website']['archive-published-de'], $website['archive-published-de']);

        // removing the archive deletes exactly the reindexed ids
        $listener->onRemoved(new RemovedEvent('published', 'Online'));
        foreach (\array_keys($admin) as $id) {
            if (\str_starts_with($id, 'archive-published-')) {
                $this->assertContains('admin ' . $id, $deleted);
            }
        }
        $this->assertContains('website archive-published-de', $deleted);
    }

    /**
     * @return array<string, array<string, mixed>> documents by id
     */
    private function provide(
        ArchiveAdminSearchProvider|ArchiveWebsiteSearchProvider $provider,
        ?ReindexConfig $config = null,
    ): array {
        $documents = [];
        foreach ($provider->provide($config ?? ReindexConfig::create()) as $document) {
            $this->assertArrayNotHasKey($document['id'], $documents, 'duplicate document id');
            $documents[$document['id']] = $document;
        }

        return $documents;
    }

    private function createWebspaceManager(): WebspaceManagerInterface
    {
        $webspace = new Webspace();
        $webspace->setKey('example');
        $webspace->setLocalizations([new Localization('de'), new Localization('en')]);
        $webspaceManager = $this->createStub(WebspaceManagerInterface::class);
        $webspaceManager->method('getWebspaceCollection')->willReturn(new WebspaceCollection(['example' => $webspace]));

        return $webspaceManager;
    }
}
