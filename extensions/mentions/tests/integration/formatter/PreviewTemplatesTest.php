<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Tests\integration\formatter;

use Flarum\Extend;
use Flarum\Formatter\Formatter;
use Flarum\Testing\integration\RefreshesFormatterCache;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;
use s9e\TextFormatter\Configurator;

/**
 * The composer preview renders from the templates converted to JavaScript. A tag whose template
 * can't be converted loses its markup there, and only a warning in the log says so.
 */
final class PreviewTemplatesTest extends TestCase
{
    use RefreshesFormatterCache;

    #[Test]
    public function the_preview_supports_every_template_of_the_bundled_extensions(): void
    {
        $this->extension('flarum-tags', 'flarum-markdown', 'flarum-bbcode', 'flarum-emoji', 'flarum-mentions');

        $tags = [];
        $unsupported = [];

        $this->extend(
            (new Extend\Formatter)->configure(function (Configurator $configurator) use (&$tags, &$unsupported): void {
                $tags = array_keys(iterator_to_array($configurator->tags));
                $configurator->javascript->onUnsupportedTemplate = function (string $tagName) use (&$unsupported): void {
                    $unsupported[] = $tagName;
                };
            })
        );

        $this->app()->getContainer()->make(Formatter::class)->getJs();

        $this->assertContains('USERMENTION', $tags);
        $this->assertContains('QUOTE', $tags);
        $this->assertSame([], $unsupported);
    }
}
