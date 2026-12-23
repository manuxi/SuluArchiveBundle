<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Integration;

use CmsIg\Seal\Adapter\AdapterInterface;
use CmsIg\Seal\Adapter\IndexerInterface;
use CmsIg\Seal\Adapter\SchemaManagerInterface;
use CmsIg\Seal\Adapter\SearcherInterface;
use CmsIg\Seal\Schema\Index;
use CmsIg\Seal\Search\Condition\EqualCondition;
use CmsIg\Seal\Search\Condition\SearchCondition;
use CmsIg\Seal\Search\Result;
use CmsIg\Seal\Search\Search;
use CmsIg\Seal\Task\TaskInterface;

/**
 * Just enough of a SEAL adapter for the website search of Sulu: full text on the
 * title and equality filters. As in the real adapters, an equality filter on a
 * multiple field matches if one of its values is equal.
 */
final class InMemorySearchAdapter implements AdapterInterface, IndexerInterface, SearcherInterface
{
    /** @var array<string, array<string, array<string, mixed>>> documents by index and id */
    private array $documents = [];

    public function getSchemaManager(): SchemaManagerInterface
    {
        throw new \LogicException('Not needed in this test.');
    }

    public function getIndexer(): IndexerInterface
    {
        return $this;
    }

    public function getSearcher(): SearcherInterface
    {
        return $this;
    }

    public function save(Index $index, array $document, array $options = []): ?TaskInterface
    {
        $this->documents[$index->name][$document['id']] = $document;

        return null;
    }

    public function delete(Index $index, string $identifier, array $options = []): ?TaskInterface
    {
        unset($this->documents[$index->name][$identifier]);

        return null;
    }

    public function bulk(
        Index $index,
        iterable $saveDocuments,
        iterable $deleteDocumentIdentifiers,
        int $bulkSize = 100,
        array $options = [],
    ): ?TaskInterface {
        throw new \LogicException('Not needed in this test.');
    }

    public function search(Search $search): Result
    {
        $documents = \array_values(\array_filter(
            $this->documents[$search->index->name] ?? [],
            fn (array $document): bool => $this->matches($document, $search->filters),
        ));

        return new Result((static function () use ($documents): \Generator {
            yield from $documents;
        })(), \count($documents));
    }

    public function count(Index $index): int
    {
        return \count($this->documents[$index->name] ?? []);
    }

    /**
     * @param array<string, mixed> $document
     * @param object[]             $filters
     */
    private function matches(array $document, array $filters): bool
    {
        foreach ($filters as $filter) {
            $matches = match (true) {
                $filter instanceof SearchCondition => false !== \stripos($document['title'], $filter->query),
                $filter instanceof EqualCondition => \in_array($filter->value, (array) ($document[$filter->field] ?? []), true),
                default => throw new \LogicException('Unsupported filter: ' . $filter::class),
            };

            if (!$matches) {
                return false;
            }
        }

        return true;
    }
}
