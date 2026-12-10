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
     * @return array<string, array{string, string, string, string[]}>
     */
    public static function remoteFontAwesomeSources(): array
    {
        return [
            'kit' => ['kit', 'fontawesome_kit_url', 'https://kit.fontawesome.com/abc123xyz.js', [
                'fontawesome-rescue',
                'fontawesome-kit-preconnect',
                'fontawesome-kit-dns-prefetch',
                'fontawesome-kit',
            ]],
            'cdn' => ['cdn', 'fontawesome_cdn_url', 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css', [
                'fontawesome-rescue',
                'fontawesome-cdn-preconnect',
                'fontawesome-cdn-dns-prefetch',
                'fontawesome-cdn',
            ]],
        ];
    }

    #[Test]
    #[DataProvider('remoteFontAwesomeSources')]
    public function core_keys_its_font_awesome_head_entries(string $source, string $urlSetting, string $url, array $keys): void
    {
        $this->setting('fontawesome_source', $source);
        $this->setting($urlSetting, $url);

        $head = [];

        $this->extend(
            (new Frontend('forum'))
                ->content(function (Document $document) use (&$head) {
                    $head = $document->head;
                })
        );

        $this->render();

        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $head);
        }
    }

    #[Test]
    public function a_core_head_entry_unset_by_key_is_not_rendered(): void
    {
        $this->setting('fontawesome_source', 'kit');
        $this->setting('fontawesome_kit_url', 'https://kit.fontawesome.com/abc123xyz.js');

        $removed = null;
        $kept = [];

        $this->extend(
            (new Frontend('forum'))
                ->content(function (Document $document) use (&$removed, &$kept) {
                    $removed = $document->head['opensearch'];
                    unset($document->head['opensearch']);
                    $kept = $document->head;
                })
        );

        $body = $this->render();

        $this->assertStringNotContainsString($removed, $body);
        $this->assertNotEmpty($kept);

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
        $this->assertGreaterThan(
            max($this->positionsOf($stylesheets, $body)),
            $this->positionOf($replacement, $body)
        );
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
        $stylesheetPositions = $this->positionsOf($stylesheets, $body);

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
}
