<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\frontend;

use Flarum\Extend;
use Flarum\Frontend\ExternalAssets\ExternalAssetManager;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ExternalAssetsLoadingTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    #[Test]
    public function payload_omits_external_assets_when_none_are_configured(): void
    {
        $body = $this->send($this->request('GET', '/'))->getBody()->getContents();

        $this->assertStringNotContainsString('"externalAssets"', $body);
    }

    #[Test]
    public function forum_payload_resolves_registered_assets_and_db_overrides(): void
    {
        $this->extend(
            (new Extend\ExternalAssets('forum'))
                ->timeout(4500)
                ->script(
                    'katex',
                    'https://cdn.jsdelivr.net/npm/katex@0.16/dist/katex.min.js',
                    global: 'katex',
                    label: 'KaTeX'
                )
                ->fallback('katex', 'https://unpkg.com/katex@0.16/dist/katex.min.js')
                ->style(
                    'hljs-theme',
                    'https://cdn.jsdelivr.net/npm/highlight.js/styles/github.min.css'
                )
                ->json(
                    'emojibase',
                    'https://cdn.jsdelivr.net/npm/emojibase-data@15.3.2/{locale}/compact.json',
                    label: 'Emoji Search Data'
                )
                ->asset(
                    'twemoji',
                    'https://cdn.jsdelivr.net/gh/jdecked/twemoji@{version}/assets/',
                    label: 'Twemoji Assets'
                )
        );

        $this->setting(ExternalAssetManager::OVERRIDES_SETTING, json_encode([
            'katex' => [
                ['url' => 'https://custom.example.com/katex.min.js', 'integrity' => 'sha384-custom'],
            ],
        ]));

        $body = $this->send($this->request('GET', '/'))->getBody()->getContents();

        $this->assertStringContainsString('"externalAssets"', $body);
        $this->assertStringContainsString('custom.example.com\/katex.min.js', $body);
        $this->assertStringContainsString('sha384-custom', $body);
        $this->assertStringContainsString('cdn.jsdelivr.net\/npm\/highlight.js\/styles\/github.min.css', $body);
        $this->assertStringContainsString('emojibase-data@15.3.2\/{locale}\/compact.json', $body);
        $this->assertStringContainsString('twemoji@{version}\/assets\/', $body);
    }

    #[Test]
    public function admin_payload_exposes_registered_external_assets(): void
    {
        $this->extend(
            (new Extend\ExternalAssets())
                ->script(
                    'katex',
                    'https://cdn.jsdelivr.net/npm/katex@0.16/dist/katex.min.js',
                    label: 'KaTeX'
                )
        );

        $body = $this->send(
            $this->request('GET', '/admin', ['authenticatedAs' => 1])
        )->getBody()->getContents();

        $this->assertStringContainsString('"externalAssetsAdmin"', $body);
        $this->assertStringContainsString('"katex"', $body);
        $this->assertStringContainsString('"KaTeX"', $body);
    }

    #[Test]
    public function settings_api_rejects_invalid_external_asset_urls(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    ExternalAssetManager::OVERRIDES_SETTING => json_encode([
                        'katex' => 'javascript:alert(1)',
                    ]),
                ],
            ])
        );

        $this->assertSame(422, $response->getStatusCode());
    }
}
