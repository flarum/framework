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
    private const CORE_HEAD_KEYS = [
        'favicon',
        'favicon-svg',
        'apple-touch-icon',
        'apple-touch-startup-image',
        'opensearch',
        'manifest',
        'fontawesome-rescue',
        'fontawesome-cdn-preconnect',
        'fontawesome-cdn-dns-prefetch',
        'fontawesome-cdn',
        'fontawesome-kit-preconnect',
        'fontawesome-kit-dns-prefetch',
        'fontawesome-kit',
    ];

    private const CORE_PRE_HEAD_KEYS = ['color-scheme'];

    /**
     * @return array<string, array{string, string, string, string[]}>
     */
    public static function remoteSources(): array
    {
        return [
            'kit' => ['kit', 'fontawesome_kit_url', 'https://kit.fontawesome.com/abc123xyz.js', [
                '<link rel="preconnect" href="https://kit.fontawesome.com" crossorigin>',
                '<link rel="dns-prefetch" href="https://kit.fontawesome.com">',
                '<script src="https://kit.fontawesome.com/abc123xyz.js"',
            ]],
            'cdn' => ['cdn', 'fontawesome_cdn_url', 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css', [
                '<link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>',
                '<link rel="dns-prefetch" href="https://cdnjs.cloudflare.com">',
                '<link rel="preload" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" as="style"',
            ]],
        ];
    }

    #[Test]
    #[DataProvider('remoteSources')]
    public function an_extension_can_keep_only_cores_head_entries(string $source, string $urlSetting, string $url, array $fontAwesomeMarkup): void
    {
        $this->setting('fontawesome_source', $source);
        $this->setting($urlSetting, $url);

        $this->extend(
            (new Frontend('forum'))
                ->content(function (Document $document) {
                    $document->head[] = '<script src="https://third-party.example/head.js"></script>';
                    $document->head['acme-analytics'] = '<script src="https://third-party.example/analytics.js"></script>';
                    $document->preHead[] = '<script src="https://third-party.example/pre-head.js"></script>';
                })
                ->content(function (Document $document) {
                    $document->head = array_intersect_key($document->head, array_flip(self::CORE_HEAD_KEYS));
                    $document->preHead = array_intersect_key($document->preHead, array_flip(self::CORE_PRE_HEAD_KEYS));
                }, -100)
        );

        $body = $this->send($this->request('GET', '/'))->getBody()->getContents();

        $this->assertStringNotContainsString('third-party.example', $body);
        $this->assertStringContainsString('<script>window.flarumRescueIconFonts=function()', $body);
        $this->assertStringContainsString('applyColorScheme("auto")', $body);

        foreach ($fontAwesomeMarkup as $markup) {
            $this->assertStringContainsString($markup, $body);
        }
    }

    #[Test]
    public function a_head_entry_keyed_like_a_pre_head_entry_leaves_both_in_place(): void
    {
        $this->extend(
            (new Frontend('forum'))
                ->content(function (Document $document) {
                    $document->head['color-scheme'] = '<style id="acme-color-scheme"></style>';
                })
        );

        $body = $this->send($this->request('GET', '/'))->getBody()->getContents();

        $preHeadScript = strpos($body, 'applyColorScheme("auto")');
        $stylesheet = strpos($body, '<link rel="stylesheet"');
        $headEntry = strpos($body, '<style id="acme-color-scheme"></style>');

        $this->assertNotFalse($preHeadScript);
        $this->assertNotFalse($stylesheet);
        $this->assertNotFalse($headEntry);
        $this->assertLessThan($stylesheet, $preHeadScript);
        $this->assertGreaterThan($stylesheet, $headEntry);
    }
}
