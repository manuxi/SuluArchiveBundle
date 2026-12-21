<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Unit\Content;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Manuxi\SuluArchiveBundle\Content\ArchiveSmartContentProvider;
use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use Manuxi\SuluArchiveBundle\Repository\ArchiveRepository;
use PHPUnit\Framework\TestCase;
use Sulu\Bundle\AdminBundle\SmartContent\SmartContentQueryEnhancer;
use Sulu\Content\Infrastructure\Doctrine\DimensionContentQueryEnhancer;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs the provider against the real DimensionContentQueryEnhancer and inspects
 * the resulting query, so a filter key the enhancer does not understand shows up
 * as a missing condition instead of passing silently.
 */
class ArchiveSmartContentProviderTest extends TestCase
{
    private QueryBuilder $queryBuilder;
    private ArchiveSmartContentProvider $provider;

    protected function setUp(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $this->queryBuilder = new QueryBuilder($entityManager);

        $archiveRepository = $this->createMock(ArchiveRepository::class);
        $archiveRepository->method('createQueryBuilder')
            ->willReturnCallback(fn (string $alias) => $this->queryBuilder->select($alias)->from(Archive::class, $alias));

        $dimensionContentRepository = $this->createMock(EntityRepository::class);
        $dimensionContentRepository->method('getClassName')->willReturn(ArchiveDimensionContent::class);

        $entityManager->method('getRepository')->willReturnCallback(
            fn (string $className) => Archive::class === $className ? $archiveRepository : $dimensionContentRepository
        );

        // Stop before the query hits a database; the built query is what we assert on.
        $entityManager->method('createQuery')->willThrowException(new QueryBuiltException());

        $this->provider = new ArchiveSmartContentProvider(
            new DimensionContentQueryEnhancer(),
            new SmartContentQueryEnhancer(),
            $entityManager,
            $this->createMock(TranslatorInterface::class),
        );
    }

    public function testTagFilterFiltersByTagIds(): void
    {
        $this->countBy(['tags' => [20], 'tagOperator' => 'OR']);

        $this->assertSame([20], $this->getParameterValue('tagIds'));
        $this->assertNull($this->queryBuilder->getParameter('tagNames'));
        $this->assertStringContainsString('filterDimensionContent.excerptTags', $this->queryBuilder->getDQL());
        $this->assertStringContainsString('filterTagId.id IN (:tagIds)', $this->queryBuilder->getDQL());
    }

    public function testTagFilterWithAndOperatorRequiresEveryTagId(): void
    {
        $this->countBy(['tags' => [20, 21], 'tagOperator' => 'AND']);

        $this->assertSame(20, $this->getParameterValue('tagIds0'));
        $this->assertSame(21, $this->getParameterValue('tagIds1'));
        $this->assertStringContainsString('filterTagId0.id = :tagIds0', $this->queryBuilder->getDQL());
        $this->assertStringContainsString('filterTagId1.id = :tagIds1', $this->queryBuilder->getDQL());
    }

    public function testCategoryFilterFiltersByCategoryIds(): void
    {
        $this->countBy(['categories' => [3], 'categoryOperator' => 'OR']);

        $this->assertSame([3], $this->getParameterValue('categoryIds'));
        $this->assertStringContainsString('filterCategoryId.id IN (:categoryIds)', $this->queryBuilder->getDQL());
    }

    public function testNoTaxonomyFilterAddsNoTaxonomyJoins(): void
    {
        $this->countBy([]);

        $this->assertStringNotContainsString('excerptTags', $this->queryBuilder->getDQL());
        $this->assertStringNotContainsString('excerptCategories', $this->queryBuilder->getDQL());
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function countBy(array $filters): void
    {
        try {
            $this->provider->countBy(\array_merge(['locale' => 'en'], $filters));
            $this->fail('Expected the query to be built and handed to the entity manager.');
        } catch (QueryBuiltException) {
        }
    }

    private function getParameterValue(string $name): mixed
    {
        $parameter = $this->queryBuilder->getParameter($name);
        $this->assertNotNull($parameter, \sprintf('Query has no parameter "%s".', $name));

        return $parameter->getValue();
    }
}

final class QueryBuiltException extends \RuntimeException
{
}
