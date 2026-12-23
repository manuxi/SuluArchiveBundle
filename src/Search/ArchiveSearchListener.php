<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Search;

use CmsIg\Seal\EngineInterface;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\CreatedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\ModifiedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\PublishedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\RemovedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\UnpublishedEvent;
use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Content\Application\ContentAggregator\ContentAggregatorInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class ArchiveSearchListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly EngineInterface $engine,
        private readonly WebspaceManagerInterface $webspaceManager,
        private readonly ContentAggregatorInterface $contentAggregator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CreatedEvent::class => 'onCreatedOrModified',
            ModifiedEvent::class => 'onCreatedOrModified',
            PublishedEvent::class => 'onPublished',
            UnpublishedEvent::class => 'onUnpublished',
            RemovedEvent::class => 'onRemoved',
        ];
    }

    public function onCreatedOrModified(CreatedEvent|ModifiedEvent $domainEvent): void
    {
        $archive = $domainEvent->getArchive();

        foreach ($this->getLocales() as $locale) {
            /** @var ArchiveDimensionContent $dimensionContent */
            $dimensionContent = $this->contentAggregator->aggregate(
                $archive,
                [
                    'locale' => $locale,
                    'stage' => DimensionContentInterface::STAGE_DRAFT,
                    'version' => DimensionContentInterface::CURRENT_VERSION,
                ]
            );

            if (!$dimensionContent->getTitle()) {
                continue;
            }

            // Update admin index only (draft changes)
            $this->indexForAdmin($archive, $dimensionContent, $locale);
        }
    }

    public function onPublished(PublishedEvent $domainEvent): void
    {
        $archive = $domainEvent->getArchive();

        foreach ($this->getLocales() as $locale) {
            /** @var ArchiveDimensionContent $dimensionContent */
            $dimensionContent = $this->contentAggregator->aggregate(
                $archive,
                [
                    'locale' => $locale,
                    'stage' => DimensionContentInterface::STAGE_LIVE,
                    'version' => DimensionContentInterface::CURRENT_VERSION,
                ]
            );

            if (!$dimensionContent->getTitle()) {
                continue;
            }

            // Update both indexes
            $this->indexForAdmin($archive, $dimensionContent, $locale);
            $this->indexForWebsite($archive, $dimensionContent, $locale);
        }
    }

    public function onUnpublished(UnpublishedEvent $domainEvent): void
    {
        $archive = $domainEvent->getArchive();
        // Only one locale is unpublished; the others stay in the website index.
        $publishedLocales = $this->getPublishedLocales($archive);

        foreach ($this->getLocales() as $locale) {
            /** @var ArchiveDimensionContent $dimensionContent */
            $dimensionContent = $this->contentAggregator->aggregate(
                $archive,
                [
                    'locale' => $locale,
                    'stage' => DimensionContentInterface::STAGE_DRAFT,
                    'version' => DimensionContentInterface::CURRENT_VERSION,
                ]
            );

            if (!$dimensionContent->getTitle()) {
                continue;
            }

            // Update admin index
            $this->indexForAdmin($archive, $dimensionContent, $locale);

            if (\in_array($locale, $publishedLocales, true)) {
                continue;
            }

            // Remove from website index
            $documentId = $this->getDocumentId($archive, $locale);
            $this->engine->deleteDocument(ArchiveSearchDocument::INDEX_WEBSITE, $documentId);
        }
    }

    /**
     * Locales that still have live content. The unpublish transition removes the
     * locale from the available locales of the unlocalized live row.
     *
     * @return string[]
     */
    private function getPublishedLocales(Archive $archive): array
    {
        foreach ($archive->getDimensionContents() as $dimensionContent) {
            if (
                null === $dimensionContent->getLocale()
                && DimensionContentInterface::STAGE_LIVE === $dimensionContent->getStage()
                && DimensionContentInterface::CURRENT_VERSION === $dimensionContent->getVersion()
            ) {
                return $dimensionContent->getAvailableLocales() ?? [];
            }
        }

        return [];
    }

    public function onRemoved(RemovedEvent $domainEvent): void
    {
        // Remove from all locale variants in both indexes
        foreach ($this->getLocales() as $locale) {
            $documentId = ArchiveSearchDocument::getId($domainEvent->getResourceId(), $locale);
            $this->engine->deleteDocument(ArchiveSearchDocument::INDEX_ADMIN, $documentId);
            $this->engine->deleteDocument(ArchiveSearchDocument::INDEX_WEBSITE, $documentId);
        }
    }

    private function indexForAdmin(Archive $archive, ArchiveDimensionContent $dimensionContent, string $locale): void
    {
        $this->engine->saveDocument(
            ArchiveSearchDocument::INDEX_ADMIN,
            ArchiveSearchDocument::createAdminDocument($archive, $dimensionContent, $locale)
        );
    }

    private function indexForWebsite(Archive $archive, ArchiveDimensionContent $dimensionContent, string $locale): void
    {
        $this->engine->saveDocument(
            ArchiveSearchDocument::INDEX_WEBSITE,
            ArchiveSearchDocument::createWebsiteDocument($archive, $dimensionContent, $locale, $this->webspaceManager)
        );
    }

    private function getDocumentId(Archive $archive, string $locale): string
    {
        return ArchiveSearchDocument::getId($archive->getId(), $locale);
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

        return array_keys($locales);
    }
}
