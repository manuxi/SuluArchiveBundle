<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Search;

use CmsIg\Seal\Reindex\ReindexConfig;
use CmsIg\Seal\Reindex\ReindexProviderInterface;
use Manuxi\SuluArchiveBundle\Repository\ArchiveRepository;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Content\Application\ContentAggregator\ContentAggregatorInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;

/**
 * Provides the website search documents (live content) of all archives for `cmsig:seal:reindex`.
 * Never published, unpublished and untranslated archives are skipped.
 */
class ArchiveWebsiteSearchProvider implements ReindexProviderInterface
{
    public function __construct(
        private readonly ArchiveRepository $archiveRepository,
        private readonly WebspaceManagerInterface $webspaceManager,
        private readonly ContentAggregatorInterface $contentAggregator,
    ) {
    }

    public static function getIndex(): string
    {
        return ArchiveSearchDocument::INDEX_WEBSITE;
    }

    public function total(): ?int
    {
        // One document per archive and locale, the number of locales per archive is not known upfront.
        return null;
    }

    public function provide(ReindexConfig $reindexConfig): \Generator
    {
        $identifiers = $reindexConfig->getIdentifiers();
        $locales = $this->getLocales();

        foreach ($this->archiveRepository->findAll() as $archive) {
            foreach ($locales as $locale) {
                $documentId = ArchiveSearchDocument::getId($archive->getId(), $locale);
                if ([] !== $identifiers && !\in_array($documentId, $identifiers, true)) {
                    continue;
                }

                $dimensionContent = ArchiveSearchDocument::loadContent(
                    $this->contentAggregator,
                    $archive,
                    $locale,
                    DimensionContentInterface::STAGE_LIVE,
                );
                if (null === $dimensionContent) {
                    continue;
                }

                yield ArchiveSearchDocument::createWebsiteDocument($archive, $dimensionContent, $locale, $this->webspaceManager);
            }
        }
    }

    /**
     * @return string[]
     */
    private function getLocales(): array
    {
        $locales = [];
        foreach ($this->webspaceManager->getWebspaceCollection() as $webspace) {
            foreach ($webspace->getAllLocalizations() as $localization) {
                $locales[$localization->getLocale()] = true;
            }
        }

        return \array_keys($locales);
    }
}
