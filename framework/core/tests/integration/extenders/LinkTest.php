<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extenders;

use Flarum\Extend;
use Flarum\Formatter\Formatter;
use Flarum\Testing\integration\RefreshesFormatterCache;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class LinkTest extends TestCase
{
    use RefreshesFormatterCache;

    protected function render(string $text): string
    {
        $formatter = $this->app()->getContainer()->make(Formatter::class);

        return $formatter->render($formatter->parse($text));
    }

    #[Test]
    public function link_with_invalid_port_still_renders()
    {
        $this->extend((new Extend\Link)->setTarget(fn () => '_self'));

        $html = $this->render('Hello https://example.org:99999/x');

        $this->assertStringContainsString('href="https://example.org:99999/x"', $html);
        $this->assertStringContainsString('rel="ugc nofollow"', $html);
    }
}
