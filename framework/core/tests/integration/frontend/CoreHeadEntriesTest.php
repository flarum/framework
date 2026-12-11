<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\frontend;

use Flarum\Extend\Frontend;
use Flarum\Frontend\Document;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class CoreHeadEntriesTest extends TestCase
{
    /**
     * @return array<string, array{array<string, string>, string, string}>
     */
    public static function coreKeyedEntries(): array
    {
        $kit = ['fontawesome_source' => 'kit', 'fontawesome_kit_url' => 'https://kit.fontawesome.com/abc123xyz.js'];
        $cdn = ['fontawesome_source' => 'cdn', 'fontawesome_cdn_url' => 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css'];

        $cases = [];

        foreach (['fontawesome-rescue', 'fontawesome-kit-preconnect', 'fontawesome-kit-dns-prefetch', 'fontawesome-kit'] as $key) {
            $cases["kit $key"] = [$kit, 'head', $key];
        }

        foreach (['fontawesome-rescue', 'fontawesome-cdn-preconnect', 'fontawesome-cdn-dns-prefetch', 'fontawesome-cdn'] as $key) {
            $cases["cdn $key"] = [$cdn, 'head', $key];
        }

        $cases['color-scheme'] = [[], 'preHead', 'color-scheme'];

        return $cases;
    }

    /**
     * @param array<string, string> $settings
     * @param 'head'|'preHead' $section
     */
    #[Test]
    #[DataProvider('coreKeyedEntries')]
    public function a_core_entry_unset_by_key_is_not_rendered(array $settings, string $section, string $key): void
    {
        foreach ($settings as $name => $value) {
            $this->setting($name, $value);
        }

        $removed = null;
        $kept = [];

        $this->extend(
            (new Frontend('forum'))
                ->content(function (Document $document) use ($section, $key, &$removed, &$kept) {
                    $removed = $document->$section[$key];
                    unset($document->$section[$key]);
                    $kept = $document->$section;
                })
        );

        $body = $this->render();

        $this->assertStringNotContainsString($removed, $body);

        foreach ($kept as $entry) {
            $this->assertStringContainsString($entry, $body);
        }
    }

    #[Test]
    public function a_core_head_entry_replaced_by_key_renders_the_replacement_after_the_stylesheet(): void
    {
        $replacement = '<link rel="search" href="https://acme.example/opensearch.xml">';
        $original = null;
        $stylesheets = [];

        $this->extend(
            (new Frontend('forum'))
                ->content(function (Document $document) use ($replacement, &$original, &$stylesheets) {
                    $original = $document->head['opensearch'];
                    $document->head['opensearch'] = $replacement;
                    $stylesheets = $document->css;
                })
        );

        $body = $this->render();

        $this->assertStringNotContainsString($original, $body);
        $this->assertGreaterThan(max($this->stylesheetPositions($stylesheets, $body)), $this->positionOf($replacement, $body));
    }

    #[Test]
    public function an_appended_head_entry_renders_after_cores_head_entries(): void
    {
        $appended = '<script src="https://acme.example/appended.js"></script>';
        $core = [];

        $this->extend(
            (new Frontend('forum'))
                ->content(function (Document $document) use ($appended, &$core) {
                    $core = $document->head;
                    $document->head[] = $appended;
                })
        );

        $body = $this->render();

        $this->assertNotEmpty($core);
        $this->assertGreaterThan(max($this->positionsOf($core, $body)), $this->positionOf($appended, $body));
    }

    #[Test]
    public function an_appended_pre_head_entry_renders_before_the_stylesheet(): void
    {
        $appended = '<script>window.acmePrePaint = true;</script>';
        $stylesheets = [];

        $this->extend(
            (new Frontend('forum'))
                ->content(function (Document $document) use ($appended, &$stylesheets) {
                    $document->preHead[] = $appended;
                    $stylesheets = $document->css;
                })
        );

        $body = $this->render();

        $this->assertLessThan(min($this->stylesheetPositions($stylesheets, $body)), $this->positionOf($appended, $body));
    }

    #[Test]
    public function a_head_entry_keyed_like_a_pre_head_entry_leaves_both_in_place(): void
    {
        $headEntry = '<style id="acme-color-scheme"></style>';
        $preHeadEntry = null;
        $stylesheets = [];

        $this->extend(
            (new Frontend('forum'))
                ->content(function (Document $document) use ($headEntry, &$preHeadEntry, &$stylesheets) {
                    $preHeadEntry = $document->preHead['color-scheme'];
                    $document->head['color-scheme'] = $headEntry;
                    $stylesheets = $document->css;
                })
        );

        $body = $this->render();
        $stylesheetPositions = $this->stylesheetPositions($stylesheets, $body);

        $this->assertLessThan(min($stylesheetPositions), $this->positionOf($preHeadEntry, $body));
        $this->assertGreaterThan(max($stylesheetPositions), $this->positionOf($headEntry, $body));
    }

    private function render(): string
    {
        return $this->send($this->request('GET', '/'))->getBody()->getContents();
    }

    private function positionOf(string $needle, string $body): int
    {
        $position = strpos($body, $needle);

        $this->assertNotFalse($position, "Not rendered: $needle");

        return $position;
    }

    /**
     * @param string[] $needles
     * @return int[]
     */
    private function positionsOf(array $needles, string $body): array
    {
        $this->assertNotEmpty($needles);

        return array_map(fn (string $needle) => $this->positionOf($needle, $body), $needles);
    }

    /**
     * @param string[] $urls
     * @return int[]
     */
    private function stylesheetPositions(array $urls, string $body): array
    {
        return $this->positionsOf(array_map(e(...), $urls), $body);
    }
}
