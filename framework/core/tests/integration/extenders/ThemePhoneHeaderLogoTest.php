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
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Filesystem\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ThemePhoneHeaderLogoTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private function html(): string
    {
        return (string) $this->send($this->request('GET', '/'))->getBody();
    }

    private function assertShown(bool $shown): void
    {
        $html = $this->html();

        $this->assertSame($shown ? 1 : 0, substr_count($html, 'class="App-phoneLogo"'));
        $this->assertSame(1, substr_count($html, 'id="home-link"'));

        if ($shown) {
            $this->assertLessThan(strpos($html, 'class="App-phoneLogo"'), strpos($html, 'id="home-link"'), "The header's logo has to stay the first one extensions find.");
        }

        $this->assertSame($shown, str_contains($html, 'App--phoneHeaderLogo'));

        $forum = json_decode((string) $this->send($this->request('GET', '/api'))->getBody(), true)['data']['attributes'];

        $this->assertSame($shown, $forum['phoneHeaderLogo']);
    }

    private function adminPayload(): ?array
    {
        $html = (string) $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]))->getBody();

        $this->assertSame(1, preg_match('#"themePhoneHeaderLogo":(null|\{[^}]*\})#', $html, $matches));

        return json_decode($matches[1], true);
    }

    #[Test]
    public function a_new_forum_keeps_the_navigation_in_the_header(): void
    {
        $this->assertShown(false);
    }

    #[Test]
    public function installing_leaves_the_choice_unsaved(): void
    {
        $this->app();

        // A saved choice would keep a new default from reaching the forum.
        $this->assertFalse($this->database()->table('settings')->where('key', 'phone_header_logo')->exists());
    }

    public static function choices(): array
    {
        return ['on' => ['1', true], 'off' => ['0', false]];
    }

    #[Test]
    #[DataProvider('choices')]
    public function the_admin_chooses_by_default(string $setting, bool $shown): void
    {
        $this->setting('phone_header_logo', $setting);

        $this->assertShown($shown);
        $this->assertNull($this->adminPayload());
    }

    #[Test]
    #[DataProvider('choices')]
    public function an_extension_overrules_the_admin(string $setting, bool $shown): void
    {
        $this->setting('phone_header_logo', $setting);
        $this->extend((new Extend\Theme())->phoneHeaderLogo(! $shown));

        $this->assertShown(! $shown);
        $this->assertSame(['show' => ! $shown, 'owner' => null], $this->adminPayload());
    }

    #[Test]
    public function a_callable_gets_its_parameters_from_the_container(): void
    {
        $this->setting('phone_header_logo', '0');
        $this->setting('acme.logo', '1');
        $this->extend((new Extend\Theme())->phoneHeaderLogo(fn (SettingsRepositoryInterface $settings) => (bool) $settings->get('acme.logo')));

        $this->assertShown(true);
    }

    #[Test]
    public function an_invokable_class_chooses(): void
    {
        $this->setting('phone_header_logo', '1');
        $this->extend((new Extend\Theme())->phoneHeaderLogo(HidesThePhoneHeaderLogo::class));

        $this->assertShown(false);
    }

    #[Test]
    public function a_callable_that_returns_null_leaves_the_choice_to_the_admin(): void
    {
        $this->setting('phone_header_logo', '1');
        $this->extend((new Extend\Theme())->phoneHeaderLogo(fn () => null));

        $this->assertShown(true);
        $this->assertNull($this->adminPayload());
    }

    #[Test]
    public function the_last_extension_to_choose_wins(): void
    {
        $this->setting('phone_header_logo', '0');
        $this->extend(
            (new Extend\Theme())->phoneHeaderLogo(false),
            (new Extend\Theme())->phoneHeaderLogo(true),
            (new Extend\Theme())->phoneHeaderLogo(fn () => null),
            (new Extend\Theme())->logoSize(height: 120),
        );

        $this->assertShown(true);
    }

    private function logo(): string
    {
        $html = $this->html();

        $this->assertSame(1, preg_match('#<div class="App-phoneLogo">\s*<a href="[^"]*"\s*>(.*?)</a>\s*</div>#s', $html, $phone));
        $this->assertSame(1, preg_match('#<div class="Header-title">\s*<a href="[^"]*"\s*id="home-link"\s*>(.*?)</a>\s*</div>#s', $html, $header));
        $this->assertSame($header[1], $phone[1]);

        return $phone[1];
    }

    private function assertLogoIs(string ...$contents): void
    {
        $this->assertSame($contents, preg_split('/\s*\n\s*/', trim($this->logo())));
    }

    private function image(string $file, string $class): string
    {
        $url = $this->app()->getContainer()->make(Factory::class)->disk('flarum-assets')->url($file);

        return '<img src="'.$url.'" alt="Acme &amp; Co" class="'.$class.'" loading="eager" fetchpriority="high" decoding="async">';
    }

    #[Test]
    public function it_shows_the_logo(): void
    {
        $this->setting('phone_header_logo', '1');
        $this->setting('forum_title', 'Acme & Co');
        $this->setting('logo_path', 'logo.png');

        $this->assertLogoIs($this->image('logo.png', 'Header-logo'));
    }

    #[Test]
    public function it_has_the_dark_mode_logo_too(): void
    {
        $this->setting('phone_header_logo', '1');
        $this->setting('forum_title', 'Acme & Co');
        $this->setting('logo_path', 'logo.png');
        $this->setting('logo_dark_mode_path', 'dark.png');

        $this->assertLogoIs(
            $this->image('logo.png', 'Header-logo'),
            $this->image('dark.png', 'Header-logo Header-logo--dark-mode'),
        );
    }

    #[Test]
    public function without_a_logo_it_shows_the_forum_title(): void
    {
        $this->setting('phone_header_logo', '1');
        $this->setting('forum_title', 'Acme & Co');

        $this->assertLogoIs('Acme &amp; Co');
    }
}

class HidesThePhoneHeaderLogo
{
    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public function __invoke(): bool
    {
        return ! $this->settings->get('phone_header_logo');
    }
}
