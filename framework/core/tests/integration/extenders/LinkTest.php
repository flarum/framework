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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\UriInterface;
use s9e\TextFormatter\Configurator;

class LinkTest extends TestCase
{
    use RefreshesFormatterCache;

    protected function render(string $text): string
    {
        $formatter = $this->app()->getContainer()->make(Formatter::class);

        return $formatter->render($formatter->parse($text));
    }

    #[Test]
    public function callbacks_set_link_attributes()
    {
        $this->extend(
            (new Extend\Link)
                ->setRel(fn (UriInterface $uri): string => 'rel-'.$uri->getHost())
                ->setTarget(fn (UriInterface $uri): string => 'target-'.$uri->getHost())
        );

        $this->assertStringContainsString(
            '<a href="https://example.org/x" rel="rel-example.org" target="target-example.org">',
            $this->render('Hello https://example.org/x')
        );
    }

    #[Test]
    #[DataProvider('urlsRejectedByUri')]
    public function link_with_url_rejected_by_uri_gets_core_defaults(string $url)
    {
        $this->extend(
            (new Extend\Formatter)->configure(fn (Configurator $configurator) => $configurator->urlConfig->allowScheme('ftp')),
            (new Extend\Link)
                ->setRel(fn (UriInterface $uri): string => 'custom')
                ->setTarget(fn (UriInterface $uri): string => '_blank')
        );

        $html = $this->render("Hello $url and https://example.com/ok");

        $this->assertStringContainsString('<a href="'.$url.'" rel="ugc nofollow">', $html);
        $this->assertStringContainsString('<a href="https://example.com/ok" rel="custom" target="_blank">', $html);
    }

    public static function urlsRejectedByUri(): array
    {
        return [
            'port out of range' => ['https://example.org:99999/x'],
            'zero-padded port' => ['https://example.org:000443/x'],
            'scheme other than http(s)' => ['ftp://example.org/x'],
        ];
    }
}
