<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Unit\Resources;

use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

class ArchiveTemplateTest extends TestCase
{
    public function testGalleryRendersTheSelectedImages(): void
    {
        // media_selection stores {ids: [...], displayOption: ...}
        $html = $this->render(['ids' => [3, 4], 'displayOption' => null]);

        $this->assertStringContainsString('src="/media/3/260x260.jpg"', $html);
        $this->assertStringContainsString('src="/media/4/260x260.jpg"', $html);
        $this->assertStringContainsString('sulu_archive.gallery', $html);
    }

    public function testNoGalleryWithoutImages(): void
    {
        $this->assertStringNotContainsString('sulu_archive.gallery', $this->render(null));
        $this->assertStringNotContainsString('sulu_archive.gallery', $this->render(['ids' => []]));
    }

    /**
     * @param array<string, mixed>|null $images
     */
    private function render(?array $images): string
    {
        $archive = new ArchiveDimensionContent(new Archive('uuid-1'));
        $archive->setTitle('Minutes');
        $archive->setImages($images);

        $twig = new Environment(new ArrayLoader([
            'base.html.twig' => '{% block content %}{% endblock %}',
            'archive.html.twig' => (string) \file_get_contents(__DIR__ . '/../../../src/Resources/views/archive.html.twig'),
        ]), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('sulu_resolve_media', static fn (int $id): array => [
            'title' => 'Image ' . $id,
            'thumbnails' => ['sulu-260x260' => '/media/' . $id . '/260x260.jpg', 'sulu-400x400' => '/media/' . $id . '/400x400.jpg'],
        ]));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFilter(new TwigFilter('format_datetime', static fn (mixed $date, string $dateFormat = '', string $timeFormat = '', ?string $locale = null): string => ''));

        return $twig->render('archive.html.twig', [
            'archive' => $archive,
            'app' => ['request' => ['locale' => 'de']],
        ]);
    }
}
