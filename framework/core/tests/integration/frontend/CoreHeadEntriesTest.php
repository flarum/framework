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
use PHPUnit\Framework\Attributes\Test;

class CoreHeadEntriesTest extends TestCase
{
    private function pageWithoutUnkeyedEntries(): string
    {
        $this->extend(
            (new Frontend('forum'))
                ->content(function (Document $document) {
                    $document->head[] = '<script src="https://third-party.example/head.js"></script>';
                    $document->preHead[] = '<script src="https://third-party.example/pre-head.js"></script>';
                })
                ->content(function (Document $document) {
                    $document->head = array_filter($document->head, is_string(...), ARRAY_FILTER_USE_KEY);
                    $document->preHead = array_filter($document->preHead, is_string(...), ARRAY_FILTER_USE_KEY);
                }, -100)
        );

        return $this->send($this->request('GET', '/'))->getBody()->getContents();
    }

    #[Test]
    public function an_extension_can_drop_other_head_entries_and_keep_the_fontawesome_kit()
    {
        $this->setting('fontawesome_source', 'kit');
        $this->setting('fontawesome_kit_url', 'https://kit.fontawesome.com/abc123xyz.js');

        $body = $this->pageWithoutUnkeyedEntries();

        $this->assertStringNotContainsString('third-party.example', $body);
        $this->assertStringContainsString('<script>window.flarumRescueIconFonts=function()', $body);
        $this->assertStringContainsString('<link rel="preconnect" href="https://kit.fontawesome.com" crossorigin>', $body);
        $this->assertStringContainsString('<link rel="dns-prefetch" href="https://kit.fontawesome.com">', $body);
        $this->assertStringContainsString('<script src="https://kit.fontawesome.com/abc123xyz.js"', $body);
        $this->assertStringContainsString('applyColorScheme("auto")', $body);
    }

    #[Test]
    public function an_extension_can_drop_other_head_entries_and_keep_the_fontawesome_cdn()
    {
        $this->setting('fontawesome_source', 'cdn');
        $this->setting('fontawesome_cdn_url', 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css');

        $body = $this->pageWithoutUnkeyedEntries();

        $this->assertStringNotContainsString('third-party.example', $body);
        $this->assertStringContainsString('<script>window.flarumRescueIconFonts=function()', $body);
        $this->assertStringContainsString('<link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>', $body);
        $this->assertStringContainsString('<link rel="dns-prefetch" href="https://cdnjs.cloudflare.com">', $body);
        $this->assertStringContainsString('<link rel="preload" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" as="style"', $body);
        $this->assertStringContainsString('applyColorScheme("auto")', $body);
    }
}
