<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Frontend\ExternalAssets;

use Flarum\Foundation\Config;
use Flarum\Frontend\ExternalAssets\ExternalAssetManager;
use Flarum\Settings\MemoryCacheSettingsRepository;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\unit\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ExternalAssetManagerTest extends TestCase
{
    #[Test]
    #[DataProvider('unsafeUrls')]
    public function it_rejects_unsafe_urls(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        ExternalAssetManager::assertSafeUrl($url);
    }

    public static function unsafeUrls(): array
    {
        return [
            [''],
            ['javascript:alert(1)'],
            ['data:text/javascript,alert(1)'],
            ['//evil.example.com/a.js'],
            ["https://cdn.example.com/a.js\n"],
        ];
    }

    #[Test]
    public function it_normalizes_sources_and_defaults_cross_origin_with_integrity(): void
    {
        $sources = ExternalAssetManager::normalizeSources([
            [
                'url' => 'https://cdn.example.com/lib.js',
                'integrity' => 'sha384-abc',
            ],
            'https://fallback.example.com/lib.js',
        ]);

        $this->assertSame([
            [
                'url' => 'https://cdn.example.com/lib.js',
                'integrity' => 'sha384-abc',
                'crossOrigin' => 'anonymous',
            ],
            [
                'url' => 'https://fallback.example.com/lib.js',
            ],
        ], $sources);
    }

    #[Test]
    public function it_supports_json_asset_types_fallbacks_and_template_placeholders(): void
    {
        $manager = new ExternalAssetManager(new Config(['url' => 'https://flarum.localhost']));
        $manager->register('emojibase', ExternalAssetManager::TYPE_JSON, 'https://cdn.jsdelivr.net/npm/emojibase-data@15.3.2/{locale}/compact.json', [
            'frontends' => ['forum'],
        ], 'pianotell-flamoji');
        $manager->addFallback('emojibase', 'https://unpkg.com/emojibase-data@15.3.2/{locale}/compact.json');
        $manager->register('twemoji', ExternalAssetManager::TYPE_ASSET, 'https://cdn.jsdelivr.net/gh/jdecked/twemoji@{version}/assets/', [
            'frontends' => ['forum'],
        ], 'flarum-emoji');

        $payload = $manager->toFrontendPayload('forum');
        $this->assertSame('json', $payload['assets']['emojibase']['type']);
        $this->assertSame([
            ['url' => 'https://cdn.jsdelivr.net/npm/emojibase-data@15.3.2/{locale}/compact.json'],
            ['url' => 'https://unpkg.com/emojibase-data@15.3.2/{locale}/compact.json'],
        ], $payload['assets']['emojibase']['sources']);
        $this->assertSame('asset', $payload['assets']['twemoji']['type']);
        $this->assertSame(
            'https://cdn.jsdelivr.net/gh/jdecked/twemoji@{version}/assets/',
            $payload['assets']['twemoji']['sources'][0]['url']
        );
    }

    #[Test]
    public function it_accepts_custom_loader_types_and_rejects_invalid_names(): void
    {
        $manager = new ExternalAssetManager(new Config(['url' => 'https://flarum.localhost']));
        $manager->register('codec', 'wasm', 'https://cdn.example.com/codec.wasm', [
            'frontends' => ['forum'],
        ]);

        $payload = $manager->toFrontendPayload('forum');
        $this->assertSame('wasm', $payload['assets']['codec']['type']);

        $this->expectException(InvalidArgumentException::class);
        $manager->register('bad', 'Bad Type!', 'https://cdn.example.com/bad.bin');
    }

    #[Test]
    public function it_validates_overrides_json(): void
    {
        $this->assertNull(ExternalAssetManager::validateOverridesJson('{}'));
        $this->assertNull(ExternalAssetManager::validateOverridesJson(json_encode([
            'katex' => [
                ['url' => 'https://custom.example.cn/katex.min.js', 'integrity' => 'sha384-abc'],
            ],
        ])));
        $this->assertNotNull(ExternalAssetManager::validateOverridesJson('not-json'));
        $this->assertNotNull(ExternalAssetManager::validateOverridesJson('["list"]'));
        $this->assertNotNull(ExternalAssetManager::validateOverridesJson(json_encode([
            'katex' => 'javascript:alert(1)',
        ])));
    }

    #[Test]
    public function it_skips_corrupted_db_entries_without_throwing_on_render(): void
    {
        $settings = $this->inMemorySettings([
            ExternalAssetManager::OVERRIDES_SETTING => json_encode([
                'bad' => 'javascript:alert(1)',
                'good' => 'https://override.example.com/good.js',
            ]),
        ]);

        $manager = new ExternalAssetManager(new Config(['url' => 'https://flarum.localhost']), $settings);
        $manager->register('bad', ExternalAssetManager::TYPE_SCRIPT, 'https://cdn.example.com/bad.js');
        $manager->register('good', ExternalAssetManager::TYPE_SCRIPT, 'https://cdn.example.com/good.js');

        $payload = $manager->toFrontendPayload('forum');
        $this->assertSame('https://cdn.example.com/bad.js', $payload['assets']['bad']['sources'][0]['url']);
        $this->assertSame('https://override.example.com/good.js', $payload['assets']['good']['sources'][0]['url']);
    }

    #[Test]
    public function it_returns_null_frontend_payload_when_empty(): void
    {
        $manager = new ExternalAssetManager(new Config(['url' => 'https://flarum.localhost']));

        $this->assertNull($manager->toFrontendPayload('forum'));
    }

    #[Test]
    public function it_uses_db_settings_and_gives_config_php_precedence(): void
    {
        $settings = $this->inMemorySettings([
            ExternalAssetManager::OVERRIDES_SETTING => json_encode([
                'katex' => ['https://db.example.cn/katex.min.js'],
            ]),
        ]);

        $codeOnlyManager = new ExternalAssetManager(new Config(['url' => 'https://flarum.localhost']));
        $codeOnlyManager->register('katex', ExternalAssetManager::TYPE_SCRIPT, 'https://cdn.jsdelivr.net/npm/katex.min.js');
        $codeOnlyManager->override('katex', 'https://code.example.com/katex.min.js');
        $this->assertSame(
            [['url' => 'https://code.example.com/katex.min.js']],
            $codeOnlyManager->toFrontendPayload('forum')['assets']['katex']['sources']
        );

        $dbManager = new ExternalAssetManager(new Config(['url' => 'https://flarum.localhost']), $settings);
        $dbManager->register('katex', ExternalAssetManager::TYPE_SCRIPT, 'https://cdn.jsdelivr.net/npm/katex.min.js', [
            'frontends' => ['forum'],
            'label' => 'KaTeX',
        ], 'acme-math');
        $dbManager->override('katex', 'https://code.example.com/katex.min.js');

        $forumPayload = $dbManager->toFrontendPayload('forum');
        $this->assertSame([['url' => 'https://db.example.cn/katex.min.js']], $forumPayload['assets']['katex']['sources']);
        $this->assertNull($dbManager->toFrontendPayload('admin'));

        $adminPayload = $dbManager->toAdminPayload();
        $this->assertFalse($adminPayload['byConfig']);
        $this->assertSame('acme-math', $adminPayload['assets'][0]['extension']);
        $this->assertSame('KaTeX', $adminPayload['assets'][0]['label']);

        $configManager = new ExternalAssetManager(new Config([
            'url' => 'https://flarum.localhost',
            'external_assets' => [
                'timeout' => 5000,
                'overrides' => [
                    'katex' => 'https://config.example.com/katex.min.js',
                ],
            ],
        ]), $settings);
        $configManager->register('katex', ExternalAssetManager::TYPE_SCRIPT, 'https://cdn.jsdelivr.net/npm/katex.min.js');
        $configManager->override('katex', 'https://code.example.com/katex.min.js');

        $configForumPayload = $configManager->toFrontendPayload('forum');
        $this->assertSame(5000, $configForumPayload['timeout']);
        $this->assertSame([['url' => 'https://config.example.com/katex.min.js']], $configForumPayload['assets']['katex']['sources']);
        $this->assertTrue($configManager->toAdminPayload()['byConfig']);
    }

    /**
     * @param array<string, string> $initial
     */
    private function inMemorySettings(array $initial): SettingsRepositoryInterface
    {
        $inner = new class($initial) implements SettingsRepositoryInterface {
            public function __construct(private array $values)
            {
            }

            public function all(): array
            {
                return $this->values;
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->values[$key] ?? $default;
            }

            public function set(string $key, mixed $value): void
            {
                $this->values[$key] = $value;
            }

            public function delete(string $keyLike): void
            {
                unset($this->values[$keyLike]);
            }
        };

        return new MemoryCacheSettingsRepository($inner);
    }
}
