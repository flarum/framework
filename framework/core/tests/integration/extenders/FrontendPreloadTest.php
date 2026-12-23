<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extenders;

use Flarum\Extend;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class FrontendPreloadTest extends TestCase
{
    private $customPreloadUrls = ['/my-preload', '/my-preload2'];

    #[Test]
    public function default_preloads_are_present()
    {
        $response = $this->send(
            $this->request('GET', '/')
        );

        $filesystem = $this->app()->getContainer()->make('filesystem')->disk('flarum-assets');

        $urls = [
            $filesystem->url('fonts/fa-solid-900.woff2'),
            $filesystem->url('fonts/fa-regular-400.woff2'),
        ];

        $body = $response->getBody()->getContents();

        foreach ($urls as $url) {
            // Versioned like the stylesheet's own font URLs (see FontAwesomeLoadingTest).
            $this->assertMatchesRegularExpression('~<link rel="preload" href="'.preg_quote($url, '~').'(\?v=[0-9a-f]+)?" as="font" type="font/woff2" crossorigin="">~', $body);
        }
    }

    #[Test]
    public function preloads_can_be_added()
    {
        $urls = $this->customPreloadUrls;

        $this->extend(
            (new Extend\Frontend('forum'))
                ->preloads(
                    array_map(function ($url): array {
                        return ['href' => $url];
                    }, $urls)
                )
        );

        $response = $this->send(
            $this->request('GET', '/')
        );
        $body = $response->getBody()->getContents();

        foreach ($urls as $url) {
            $this->assertStringContainsString("<link rel=\"preload\" href=\"$url\">", $body);
        }
    }

    #[Test]
    public function preloads_can_be_added_via_callable()
    {
        $urls = $this->customPreloadUrls;

        $this->extend(
            (new Extend\Frontend('forum'))
                ->preloads(function () use ($urls): array {
                    return array_map(function ($url): array {
                        return ['href' => $url];
                    }, $urls);
                })
        );

        $response = $this->send(
            $this->request('GET', '/')
        );
        $body = $response->getBody()->getContents();

        foreach ($urls as $url) {
            $this->assertStringContainsString("<link rel=\"preload\" href=\"$url\">", $body);
        }
    }
}
