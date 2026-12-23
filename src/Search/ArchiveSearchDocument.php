<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Search;

use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Sulu\Content\Application\ContentAggregator\ContentAggregatorInterface;
use Sulu\Content\Domain\Exception\ContentNotFoundException;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;

/**
 * Builds the search documents of an archive. The search listener and the reindex
 * providers share it, so that saving and reindexing write the same document ids.
 *
 * @internal
 */
final class ArchiveSearchDocument
{
    public const INDEX_ADMIN = 'admin';

    public const INDEX_WEBSITE = 'website';

    public static function getId(string $archiveId, string $locale): string
    {
        return 'archive-' . $archiveId . '-' . $locale;
    }

    /**
     * Returns the merged content of the archive in the locale and stage, or null if the
     * archive has no content there: never published, unpublished, not translated or
     * incomplete data (no rows at all, no title).
     */
    public static function loadContent(
        ContentAggregatorInterface $contentAggregator,
        Archive $archive,
        string $locale,
        string $stage,
    ): ?ArchiveDimensionContent {
        try {
            $dimensionContent = $contentAggregator->aggregate($archive, [
                'locale' => $locale,
                'stage' => $stage,
                'version' => DimensionContentInterface::CURRENT_VERSION,
            ]);
        } catch (ContentNotFoundException) {
            return null;
        }

        // Only the unlocalized row exists: the archive is not available in this locale.
        if (!$dimensionContent instanceof ArchiveDimensionContent || null === $dimensionContent->getLocale()) {
            return null;
        }

        if (!$dimensionContent->getTitle()) {
            return null;
        }

        return $dimensionContent;
    }

    /**
     * @return array<string, mixed>
     */
    public static function createAdminDocument(Archive $archive, ArchiveDimensionContent $dimensionContent, string $locale): array
    {
        return [
            'id' => self::getId($archive->getId(), $locale),
            'resourceKey' => Archive::RESOURCE_KEY,
            'resourceId' => $archive->getId(),
            'locale' => $locale,
            'securityContext' => Archive::SECURITY_CONTEXT,
            'title' => $dimensionContent->getTitle() ?? '',
            'content' => self::getContent($dimensionContent),
            'mediaId' => $dimensionContent->getImage()?->getId(),
            'changedAt' => $dimensionContent->getChanged()->format('c'),
            'createdAt' => $dimensionContent->getCreated()->format('c'),
            'published' => self::isPublished($dimensionContent) ? '1' : '0',
            'workflowPlace' => $dimensionContent->getWorkflowPlace(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function createWebsiteDocument(
        Archive $archive,
        ArchiveDimensionContent $dimensionContent,
        string $locale,
        WebspaceManagerInterface $webspaceManager,
    ): array {
        return [
            'id' => self::getId($archive->getId(), $locale),
            'resourceKey' => Archive::RESOURCE_KEY,
            'resourceId' => $archive->getId(),
            'locale' => $locale,
            'webspaces' => self::getWebspaceKeys($dimensionContent, $webspaceManager, $locale),
            'title' => $dimensionContent->getTitle() ?? '',
            'url' => $dimensionContent->getRoute()?->getSlug() ?? '',
            'content' => self::getContent($dimensionContent),
            'mediaId' => $dimensionContent->getImage()?->getId(),
        ];
    }

    /**
     * The website search of Sulu only returns documents of the current webspace. As for Sulu's articles that is the
     * main webspace of the content (archives have no additional webspaces). Old data without main webspace belongs
     * to every webspace that has the locale.
     *
     * @return string[]
     */
    private static function getWebspaceKeys(
        ArchiveDimensionContent $dimensionContent,
        WebspaceManagerInterface $webspaceManager,
        string $locale,
    ): array {
        $mainWebspace = $dimensionContent->getMainWebspace();
        if ($mainWebspace) {
            return [$mainWebspace];
        }

        $keys = [];
        foreach ($webspaceManager->getWebspaceCollection() as $webspace) {
            foreach ($webspace->getAllLocalizations() as $localization) {
                if ($localization->getLocale() === $locale) {
                    $keys[] = $webspace->getKey();

                    break;
                }
            }
        }

        return $keys;
    }

    /**
     * @return string[]
     */
    private static function getContent(ArchiveDimensionContent $dimensionContent): array
    {
        return \array_values(\array_filter([
            $dimensionContent->getSubtitle(),
            $dimensionContent->getSummary(),
            $dimensionContent->getText(),
            $dimensionContent->getFooter(),
        ]));
    }

    /**
     * The live dimension only exists for published content. Its workflowPlace is NULL when written by Sulu 3,
     * so only the draft dimension can be judged by it.
     */
    private static function isPublished(ArchiveDimensionContent $dimensionContent): bool
    {
        return DimensionContentInterface::STAGE_LIVE === $dimensionContent->getStage()
            || WorkflowInterface::WORKFLOW_PLACE_PUBLISHED === $dimensionContent->getWorkflowPlace();
    }
}
