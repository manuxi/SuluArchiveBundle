<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use Manuxi\SuluArchiveBundle\Twig\ArchiveTwigExtension;
use Sulu\Component\Localization\Localization;
use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Content\Application\ContentResolver\ContentResolverInterface;

/**
 * sulu_get_archives: the limit counts archives, not dimension content rows,
 * and unpublished archives neither break the call nor show up.
 */
class GetArchivesTest extends SqliteArchiveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        for ($i = 1; $i <= 6; ++$i) {
            $this->createArchive('archive-' . $i, ['de' => 'Archiv ' . $i, 'en' => 'Archive ' . $i], published: ['de', 'en']);
        }
        $this->createArchive('archive-0-draft', ['de' => 'Entwurf']);
        $this->createArchive('archive-7-unpublished', ['de' => 'Zurückgezogen'], unpublished: ['de']);
        $this->createArchive('archive-8-english-only', ['de' => 'Nur Entwurf', 'en' => 'English only'], published: ['en']);
        $this->flushAndClear();
    }

    public function testLimitCountsArchives(): void
    {
        $extension = $this->createTwigExtension();

        foreach ([1 => 1, 2 => 2, 4 => 4, 6 => 6, 10 => 6] as $limit => $expected) {
            $this->entityManager->clear();
            $titles = \array_column($extension->getArchives([], [], 'de', $limit), 'title');

            $this->assertCount($expected, $titles, 'limit ' . $limit);
            $this->assertSame(\array_slice(['Archiv 1', 'Archiv 2', 'Archiv 3', 'Archiv 4', 'Archiv 5', 'Archiv 6'], 0, $expected), $titles);
        }
    }

    public function testOnlyArchivesPublishedInTheLocaleAreReturned(): void
    {
        $extension = $this->createTwigExtension();

        $this->assertCount(7, $extension->getArchives([], [], 'en', 10));
        $this->assertNotContains('English only', \array_column($extension->getArchives([], [], 'de', 10), 'title'));
    }

    public function testFilterByUuids(): void
    {
        $titles = \array_column(
            $this->createTwigExtension()->getArchives(['uuids' => ['archive-2', 'archive-0-draft', 'archive-5']], [], 'de', 10),
            'title'
        );

        $this->assertSame(['Archiv 2', 'Archiv 5'], $titles);
    }

    private function createTwigExtension(): ArchiveTwigExtension
    {
        $contentResolver = $this->createStub(ContentResolverInterface::class);
        $contentResolver->method('resolve')->willReturnCallback(
            static fn (ArchiveDimensionContent $dimensionContent): array => ['title' => $dimensionContent->getTitle()]
        );

        $requestAnalyzer = $this->createStub(RequestAnalyzerInterface::class);
        $requestAnalyzer->method('getCurrentLocalization')->willReturn(new Localization('de'));

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($this->archiveRepository);

        return new ArchiveTwigExtension($entityManager, $this->contentAggregator, $contentResolver, $requestAnalyzer);
    }
}
