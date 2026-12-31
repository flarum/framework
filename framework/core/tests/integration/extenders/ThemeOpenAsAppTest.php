<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extenders;

use Flarum\Extend;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ThemeOpenAsAppTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extend((new Extend\Theme())->appIcon(__DIR__.'/../../fixtures/assets/avatar.png'));
    }

    private function get(string $path, array $options = []): string
    {
        $response = $this->send($this->request('GET', $path, $options));

        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    private function assertOpensAsApp(bool $opens): void
    {
        $page = $this->get('/');

        $this->assertSame($opens ? 'standalone' : 'browser', json_decode($this->get('/manifest'), true)['display']);
        $this->assertSame($opens, str_contains($page, 'web-app-capable'));
        $this->assertSame($opens, str_contains($page, 'apple-touch-startup-image'));
        $this->assertSame($opens, str_contains($this->get('/sw'), 'offlinePage('));
        $this->assertSame($opens, json_decode($this->get('/api'), true)['data']['attributes']['serviceWorker']);
        $this->assertSame($opens ? 200 : 404, $this->send($this->request('GET', '/splash/1179x2556'))->getStatusCode());
    }

    private function adminPayload(): ?array
    {
        $this->assertSame(1, preg_match('#"themeOpenAsApp":(null|\{[^}]*\})#', $this->get('/admin', ['authenticatedAs' => 1]), $matches));

        return json_decode($matches[1], true);
    }

    public static function choices(): array
    {
        return ['on' => ['1', true], 'off' => ['0', false]];
    }

    #[Test]
    #[DataProvider('choices')]
    public function the_admin_chooses_by_default(string $setting, bool $opens): void
    {
        $this->setting('open_as_app', $setting);

        $this->assertOpensAsApp($opens);
        $this->assertNull($this->adminPayload());
    }

    #[Test]
    #[DataProvider('choices')]
    public function an_extension_overrules_the_admin(string $setting, bool $opens): void
    {
        $this->setting('open_as_app', $setting);
        $this->extend((new Extend\Theme())->openAsApp(! $opens));

        $this->assertOpensAsApp(! $opens);
        $this->assertSame(['open' => ! $opens, 'owner' => null], $this->adminPayload());
    }

    #[Test]
    public function a_callable_gets_its_parameters_from_the_container(): void
    {
        $this->setting('open_as_app', '0');
        $this->setting('acme.app', '1');
        $this->extend((new Extend\Theme())->openAsApp(fn (SettingsRepositoryInterface $settings) => (bool) $settings->get('acme.app')));

        $this->assertOpensAsApp(true);
    }

    #[Test]
    public function a_callable_that_returns_null_leaves_the_choice_to_the_admin(): void
    {
        $this->setting('open_as_app', '0');
        $this->extend((new Extend\Theme())->openAsApp(fn () => null));

        $this->assertOpensAsApp(false);
        $this->assertNull($this->adminPayload());
    }

    #[Test]
    public function the_last_extension_to_choose_wins(): void
    {
        $this->setting('open_as_app', '0');
        $this->extend(
            (new Extend\Theme())->openAsApp(false),
            (new Extend\Theme())->openAsApp(),
            (new Extend\Theme())->openAsApp(fn () => null),
            (new Extend\Theme())->phoneHeaderLogo(false),
        );

        $this->assertOpensAsApp(true);
    }
}
