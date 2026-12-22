<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Unit\Preview;

use Doctrine\ORM\EntityManagerInterface;
use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use Manuxi\SuluArchiveBundle\Preview\ArchiveObjectProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Sulu\Bundle\AdminBundle\Metadata\MetadataProviderRegistry;
use Sulu\Bundle\PreviewBundle\Preview\PreviewContext;
use Sulu\Content\Application\ContentAggregator\ContentAggregatorInterface;
use Sulu\Content\Application\ContentDataMapper\ContentDataMapperInterface;
use Sulu\Content\Application\ContentNormalizer\ContentNormalizerInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;

/**
 * The live preview has to apply the unsaved form data to the object it renders.
 */
class ArchiveObjectProviderTest extends TestCase
{
    public function testUnsavedFormDataIsMappedOntoThePreviewObject(): void
    {
        $archive = new Archive('uuid-1');
        $draft = new ArchiveDimensionContent($archive);
        $draft->setStage(DimensionContentInterface::STAGE_DRAFT);
        $draft->setLocale('de');
        $draft->setTitle('Saved');
        $archive->addDimensionContent($draft);

        $mapped = [];
        $dataMapper = $this->createStub(ContentDataMapperInterface::class);
        $dataMapper->method('map')->willReturnCallback(
            static function ($collection, array $dimensionAttributes, array $data) use (&$mapped): void {
                $mapped = $data;
                foreach ($collection as $dimensionContent) {
                    if ('de' === $dimensionContent->getLocale() && isset($data['title'])) {
                        $dimensionContent->setTitle($data['title']);
                    }
                }
            }
        );

        // newer Sulu versions aggregate the mapped draft again
        $aggregator = $this->createStub(ContentAggregatorInterface::class);
        $aggregator->method('aggregate')->willReturn($draft);

        $provider = $this->createProvider($dataMapper, $aggregator);
        $context = new PreviewContext('uuid-1', 'de');
        $defaults = ['object' => $draft];

        $defaults = $provider->updateValues($context, $defaults, ['title' => 'Unsaved', 'subtitle' => 'New']);
        $this->assertSame(['title' => 'Unsaved', 'subtitle' => 'New'], $mapped);
        $this->assertSame('Unsaved', $defaults['object']->getTitle());

        $defaults = $provider->updateContext($context, $defaults, ['template' => 'archive_basic']);
        $this->assertSame('archive_basic', $defaults['object']->getTemplateKey());
    }

    public function testPreviewIsSecuredWithTheArchiveContext(): void
    {
        $provider = $this->createProvider($this->createStub(ContentDataMapperInterface::class));

        $this->assertSame(Archive::SECURITY_CONTEXT, $provider->getSecurityContext(new PreviewContext('uuid-1', 'de')));
    }

    private function createProvider(
        ContentDataMapperInterface $dataMapper,
        ?ContentAggregatorInterface $aggregator = null,
    ): ArchiveObjectProvider {
        return new ArchiveObjectProvider(
            new MetadataProviderRegistry($this->createStub(ContainerInterface::class)),
            $this->createStub(EntityManagerInterface::class),
            $aggregator ?? $this->createStub(ContentAggregatorInterface::class),
            $dataMapper,
            Archive::class,
            Archive::SECURITY_CONTEXT,
            $this->createStub(ContentNormalizerInterface::class),
        );
    }
}
