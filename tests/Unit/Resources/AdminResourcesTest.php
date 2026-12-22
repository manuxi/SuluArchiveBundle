<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Unit\Resources;

use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class AdminResourcesTest extends TestCase
{
    private const RESOURCES = __DIR__ . '/../../../src/Resources';

    public function testArchiveSettingsFormIsShownInTheSettingsTab(): void
    {
        // Sulu shows only forms tagged as content settings form in the settings tab.
        $document = new \DOMDocument();
        $document->load(self::RESOURCES . '/config/forms/archive_settings.xml');
        $xPath = new \DOMXPath($document);
        $xPath->registerNamespace('x', 'http://schemas.sulu.io/template/template');

        $tags = $xPath->query('/x:form/x:tag[@name="sulu_content.content_settings_form"]');
        $this->assertNotFalse($tags);
        $this->assertSame(1, $tags->count());

        /** @var \DOMElement $tag */
        $tag = $tags->item(0);
        $this->assertSame(ArchiveDimensionContent::class, $tag->getAttribute('instanceOf'));

        $properties = [];
        foreach ($xPath->query('//x:property') ?: [] as $property) {
            \assert($property instanceof \DOMElement);
            $properties[] = $property->getAttribute('name');
        }
        $this->assertSame(['showDate', 'showAuthor'], $properties);
    }

    public function testAllAdminTranslationKeysUsedInFormsAndConfigurationExist(): void
    {
        $keys = [];
        foreach (\glob(self::RESOURCES . '/config/forms/*.xml') ?: [] as $file) {
            \preg_match_all('/>(sulu_archive\.[a-z0-9_.]+)</', (string) \file_get_contents($file), $matches);
            $keys = \array_merge($keys, $matches[1]);
        }
        // labels of the field types configured for sulu_admin
        \preg_match_all(
            "/'(?:label|overlay_title|empty_text|title)' => '(sulu_archive\\.[a-z0-9_.]+)'/",
            (string) \file_get_contents(__DIR__ . '/../../../src/DependencyInjection/SuluArchiveExtension.php'),
            $matches
        );
        $this->assertContains('sulu_archive.select_archives', $matches[1]);
        $keys = \array_unique(\array_merge($keys, $matches[1]));

        foreach (['de', 'en'] as $locale) {
            $catalogue = $this->flatten(Yaml::parseFile(self::RESOURCES . '/translations/admin.' . $locale . '.yaml'));
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $catalogue, $key . ' missing in admin.' . $locale . '.yaml');
            }
        }
    }

    /**
     * @param array<string, mixed> $tree
     *
     * @return array<string, string>
     */
    private function flatten(array $tree, string $prefix = ''): array
    {
        $result = [];
        foreach ($tree as $key => $value) {
            $path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
            if (\is_array($value)) {
                $result += $this->flatten($value, $path);
            } else {
                $result[$path] = (string) $value;
            }
        }

        return $result;
    }
}
