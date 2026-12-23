<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\Driver\SimplifiedXmlDriver;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Manuxi\SuluArchiveBundle\Content\Merger\ArchiveUnlocalizedFieldsMerger;
use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use Manuxi\SuluArchiveBundle\Repository\ArchiveRepository;
use PHPUnit\Framework\TestCase;
use Sulu\Content\Application\ContentAggregator\ContentAggregator;
use Sulu\Content\Application\ContentAggregator\ContentAggregatorInterface;
use Sulu\Content\Application\ContentMerger\ContentMerger;
use Sulu\Content\Application\ContentMerger\Merger\MergerInterface;
use Sulu\Content\Application\ContentMerger\Merger\WebspaceMerger;
use Sulu\Content\Application\ContentMerger\Merger\WorkflowMerger;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Sulu\Content\Infrastructure\Doctrine\DimensionContentQueryEnhancer;
use Sulu\Route\Domain\Model\Route;
use Symfony\Component\PropertyAccess\PropertyAccess;

/**
 * Runs the real archive mapping and repository on an in-memory SQLite database.
 *
 * Associations to other Sulu entities (users, media, contacts, tags, categories)
 * are stripped from the mapping, they play no role in these tests. Routes are
 * mapped, with the naming strategy of Sulu as its route listener expects it.
 */
abstract class SqliteArchiveTestCase extends TestCase
{
    protected EntityManagerInterface $entityManager;

    protected ArchiveRepository $archiveRepository;

    protected ContentAggregatorInterface $contentAggregator;

    private static ?string $mappingDirectory = null;

    protected function setUp(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is required.');
        }

        $config = ORMSetup::createConfiguration(true);
        $config->setMetadataDriverImpl(new SimplifiedXmlDriver(
            [
                self::getMappingDirectory() => 'Manuxi\\SuluArchiveBundle\\Entity',
                \dirname((string) (new \ReflectionClass(Route::class))->getFileName(), 4) . '/config/doctrine/Route' => 'Sulu\\Route\\Domain\\Model',
            ],
            '.orm.xml'
        ));
        $config->setNamingStrategy(new UnderscoreNamingStrategy(\CASE_LOWER, true));
        if (\method_exists($config, 'enableNativeLazyObjects') && \PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        }

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $this->entityManager = new EntityManager($connection, $config);

        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->createSchema([
            $this->entityManager->getClassMetadata(Archive::class),
            $this->entityManager->getClassMetadata(ArchiveDimensionContent::class),
            $this->entityManager->getClassMetadata(Route::class),
        ]);

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $this->archiveRepository = new ArchiveRepository($registry, new DimensionContentQueryEnhancer());

        $this->contentAggregator = new ContentAggregator(new ContentMerger(
            [new WorkflowMerger(), new WebspaceMerger(), new ArchiveUnlocalizedFieldsMerger(), self::createTitleMerger()],
            PropertyAccess::createPropertyAccessor()
        ));
    }

    /**
     * Creates the rows Sulu writes for an archive: unlocalized and localized
     * draft rows, and for each published locale the live rows.
     *
     * @param array<string, string> $titles   locale => title
     * @param string[]              $published locales with a live version
     * @param string[]              $unpublished locales that were published and unpublished again
     */
    protected function createArchive(string $uuid, array $titles, array $published = [], array $unpublished = []): Archive
    {
        $archive = new Archive($uuid);
        $this->entityManager->persist($archive);

        $this->addRow($archive, DimensionContentInterface::STAGE_DRAFT, null, null);
        foreach ($titles as $locale => $title) {
            $row = $this->addRow($archive, DimensionContentInterface::STAGE_DRAFT, $locale, $title);
            $row->setWorkflowPlace(\in_array($locale, $published, true)
                ? WorkflowInterface::WORKFLOW_PLACE_PUBLISHED
                : WorkflowInterface::WORKFLOW_PLACE_UNPUBLISHED);
            if (\in_array($locale, $published, true)) {
                $row->setWorkflowPublished(new \DateTimeImmutable('2026-01-01'));
            }
        }

        if ([] !== $published || [] !== $unpublished) {
            // Sulu keeps the unlocalized live row after the last unpublish.
            $this->addRow($archive, DimensionContentInterface::STAGE_LIVE, null, null);
        }

        foreach ($published as $locale) {
            // Sulu 3 leaves workflowPlace empty on live rows.
            $this->addRow($archive, DimensionContentInterface::STAGE_LIVE, $locale, $titles[$locale])
                ->setWorkflowPublished(new \DateTimeImmutable('2026-01-01'));
            // and keeps a version of every publication
            $this->addRow($archive, DimensionContentInterface::STAGE_LIVE, $locale, $titles[$locale], 1_700_000_000);
        }

        return $archive;
    }

    protected function flushAndClear(): void
    {
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    protected function addRow(Archive $archive, string $stage, ?string $locale, ?string $title, int $version = 0): ArchiveDimensionContent
    {
        $row = new ArchiveDimensionContent($archive);
        $row->setStage($stage);
        $row->setLocale($locale);
        $row->setVersion($version);
        $row->setTitle($title);
        $row->setTemplateKey('archive');
        $archive->addDimensionContent($row);
        $this->entityManager->persist($row);

        return $row;
    }

    private static function createTitleMerger(): MergerInterface
    {
        return new class() implements MergerInterface {
            public function merge(object $targetObject, object $sourceObject): void
            {
                if ($targetObject instanceof ArchiveDimensionContent
                    && $sourceObject instanceof ArchiveDimensionContent
                    && null !== $sourceObject->getTitle()
                ) {
                    $targetObject->setTitle($sourceObject->getTitle());
                }
                if ($targetObject instanceof ArchiveDimensionContent
                    && $sourceObject instanceof ArchiveDimensionContent
                    && null !== $sourceObject->getTemplateKey()
                ) {
                    $targetObject->setTemplateKey($sourceObject->getTemplateKey());
                }
            }
        };
    }

    private static function getMappingDirectory(): string
    {
        if (null !== self::$mappingDirectory) {
            return self::$mappingDirectory;
        }

        $directory = \sys_get_temp_dir() . '/sulu-archive-bundle-test-mapping-routes-' . \md5(__DIR__);
        if (!\is_dir($directory)) {
            \mkdir($directory, 0777, true);
        }

        foreach (['Archive', 'ArchiveDimensionContent'] as $name) {
            $document = new \DOMDocument();
            $document->load(__DIR__ . '/../../src/Resources/config/doctrine/' . $name . '.orm.xml');
            $xPath = new \DOMXPath($document);
            $xPath->registerNamespace('d', 'http://doctrine-project.org/schemas/orm/doctrine-mapping');

            foreach ($xPath->query('//d:many-to-one|//d:many-to-many') ?: [] as $node) {
                $target = (string) $node->getAttribute('target-entity');
                if (\str_starts_with($target, 'Sulu\\') && Route::class !== $target) {
                    $node->parentNode?->removeChild($node);
                }
            }

            $document->save($directory . '/' . $name . '.orm.xml');
        }

        return self::$mappingDirectory = $directory;
    }
}
