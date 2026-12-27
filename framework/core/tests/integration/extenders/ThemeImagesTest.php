<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extenders;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Forum\Branding\Branding;
use Flarum\Mail\EmailLogo;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Filesystem\Filesystem;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use League\Flysystem\UnableToCheckExistence;
use Mockery as m;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\Test;

class ThemeImagesTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="red"/></svg>';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/flarum-theme-images-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*'));
        rmdir($this->dir);

        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function allowedRepeatedQueries(): array
    {
        return [
            // Drawing theme images writes each image's settings, once.
            'into '.$this->database()->getQueryGrammar()->wrapTable('settings'),
        ];
    }

    private function png(string $name, int $width, int $height, array $rgb = [255, 0, 0]): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
        imagepng($image, $path = "$this->dir/$name");

        return $path;
    }

    private function svg(string $name): string
    {
        file_put_contents($path = "$this->dir/$name", self::SVG);

        return $path;
    }

    private function assets(): Filesystem
    {
        return $this->app()->getContainer()->make('filesystem')->disk('flarum-assets');
    }

    private function forum(): array
    {
        $response = $this->send($this->request('GET', '/api', ['authenticatedAs' => 1]));

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    private function stored(string $url): string
    {
        return $this->assets()->get(basename(parse_url($url, PHP_URL_PATH)));
    }

    private function html(): string
    {
        return (string) $this->send($this->request('GET', '/'))->getBody();
    }

    #[Test]
    public function a_logo_set_by_a_theme_is_stored_like_an_uploaded_one(): void
    {
        $this->extend((new Extend\Theme())->logo($this->png('logo.png', 800, 200)));

        $logo = $this->stored($this->forum()['logoUrl']);

        $this->assertEquals([360, 90, IMAGETYPE_WEBP], array_slice(getimagesizefromstring($logo), 0, 3));
    }

    #[Test]
    public function an_svg_logo_with_a_size_is_used_as_it_is(): void
    {
        $svg = str_replace('viewBox', 'width="20" height="20" viewBox', self::SVG);
        file_put_contents($logo = "$this->dir/logo.svg", $svg);
        file_put_contents($dark = "$this->dir/logo-dark.svg", $svg);

        $this->extend((new Extend\Theme())->logo($logo)->logoDarkMode($dark));

        $forum = $this->forum();

        $this->assertSame($svg, $this->stored($forum['logoUrl']));
        $this->assertSame($svg, $this->stored($forum['logoDarkModeUrl']));
    }

    #[Test]
    public function an_svg_logo_without_a_size_gets_the_height_logos_are_stored_at(): void
    {
        $this->extend(
            (new Extend\Theme())
                ->logo($this->svg('logo.svg'))
                ->logoDarkMode($this->svg('logo-dark.svg'))
                ->logoSize(height: 120)
        );

        $forum = $this->forum();

        foreach (['logoUrl', 'logoDarkModeUrl'] as $logo) {
            $svg = simplexml_load_string($this->stored($forum[$logo]));

            $this->assertSame(['120', '120'], [(string) $svg['width'], (string) $svg['height']], $logo);
        }
    }

    /**
     * Stores a logo and its state as Flarum 2.1.1 did.
     */
    private function drawnByAnEarlierVersion(string $file, string $path): void
    {
        $signature = md5(json_encode([2, 'logo', [md5_file($file)], null, ['height' => 90, 'quality' => 90]]));

        $this->setting('theme_images', json_encode(['images' => ['logo' => ['signature' => $signature, 'paths' => ['image' => $path], 'replaced' => []]], 'retired' => []]));
        $this->assets()->put($path, (string) file_get_contents($file));
    }

    #[Test]
    public function an_svg_logo_without_a_size_stored_by_an_earlier_version_is_drawn_again(): void
    {
        $this->extend((new Extend\Theme())->logo($file = $this->svg('logo.svg')));
        $this->drawnByAnEarlierVersion($file, 'theme-logo-image-earlier.svg');

        $this->assertSame('90', (string) simplexml_load_string($this->stored((string) $this->logoUrl()))['width']);
    }

    #[Test]
    public function any_other_logo_stored_by_an_earlier_version_is_kept(): void
    {
        $this->extend((new Extend\Theme())->logo($file = $this->png('logo.png', 800, 200)));
        $this->drawnByAnEarlierVersion($file, 'theme-logo-image-earlier.webp');

        $this->assertSame('theme-logo-image-earlier.webp', $this->file($this->logoUrl()));
    }

    #[Test]
    public function a_favicon_and_app_icon_set_by_a_theme_are_linked_in_the_page(): void
    {
        $this->extend(
            (new Extend\Theme())
                ->favicon($this->png('favicon.png', 64, 64), svg: $this->svg('favicon.svg'))
                ->appIcon($this->png('icon.png', 512, 512), background: '#123456')
        );

        $html = $this->html();

        $this->assertMatchesRegularExpression('#<link rel="icon" href="[^"]+\.ico" sizes="32x32">#', $html);
        $this->assertMatchesRegularExpression('#<link rel="icon" href="[^"]+\.svg" type="image/svg\+xml">#', $html);
        $this->assertMatchesRegularExpression('#<link rel="apple-touch-icon" href="[^"]+\.png">#', $html);
    }

    #[Test]
    public function the_app_icon_background_a_theme_sets_is_used(): void
    {
        $this->extend((new Extend\Theme())->appIcon($this->png('icon.png', 512, 400), background: '#123456'));

        $apple = imagecreatefromstring($this->stored($this->forum()['appleTouchIconUrl']));

        $this->assertSame(0x123456, imagecolorat($apple, 90, 2) & 0xFFFFFF);
    }

    #[Test]
    public function an_image_a_theme_sets_cannot_be_uploaded_or_removed(): void
    {
        $this->extend((new Extend\Theme())->logo($this->svg('logo.svg')));

        $file = $this->png('upload.png', 400, 100);

        $upload = $this->send(
            $this->request('POST', '/api/logo', ['authenticatedAs' => 1])
                ->withUploadedFiles(['logo' => new UploadedFile(new Stream($file), filesize($file), UPLOAD_ERR_OK, 'logo.png', 'image/png')])
        );
        $remove = $this->send($this->request('DELETE', '/api/logo', ['authenticatedAs' => 1]));

        $this->assertEquals(422, $upload->getStatusCode());
        $this->assertEquals(422, $remove->getStatusCode());
    }

    #[Test]
    public function the_admin_page_knows_which_images_a_theme_sets(): void
    {
        $this->extend((new Extend\Theme())->logo($this->svg('logo.svg'))->appIcon($this->png('icon.png', 512, 512)));

        $html = (string) $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]))->getBody();

        preg_match('#"themeImages":(\{[^}]*\})#', $html, $matches);

        $this->assertSame(['logo', 'app_icon'], array_keys(json_decode($matches[1] ?? '{}', true)));
    }

    /**
     * Each request resolves its own, as a forum's requests do.
     */
    private function logoUrl(): ?string
    {
        return $this->app()->getContainer()->make(Branding::class)->logoUrl();
    }

    private function faviconUrl(): ?string
    {
        return $this->app()->getContainer()->make(Branding::class)->faviconUrl();
    }

    #[Test]
    public function a_changed_theme_image_is_drawn_again(): void
    {
        $file = $this->png('logo.png', 800, 200);

        $this->extend((new Extend\Theme())->logo($file));

        $first = $this->logoUrl();

        $this->png('logo.png', 400, 200, [0, 0, 255]);
        touch($file, time() + 5);
        clearstatcache();

        $second = $this->logoUrl();

        $this->assertNotSame($first, $second);
        $this->assertEquals([180, 90], array_slice(getimagesizefromstring($this->stored($second)), 0, 2));
    }

    #[Test]
    public function an_unchanged_theme_image_is_not_drawn_again(): void
    {
        $this->extend((new Extend\Theme())->logo($this->png('logo.png', 800, 200)));

        $path = basename(parse_url($this->logoUrl(), PHP_URL_PATH));
        $this->assets()->delete($path);

        $this->logoUrl();

        $this->assertFalse($this->assets()->exists($path));
    }

    #[Test]
    public function a_theme_image_whose_files_are_gone_is_drawn_again_once_the_cache_is_cleared(): void
    {
        $this->extend((new Extend\Theme())->favicon($this->png('icon.png', 512, 512)));

        $png = $this->file($this->faviconUrl());
        $this->assets()->delete($png);

        $this->app()->getContainer()->make(Repository::class)->flush();

        $this->assertSame($png, $this->file($this->faviconUrl()));
        $this->assertTrue($this->assets()->exists($png));
    }

    #[Test]
    public function theme_image_files_are_looked_for_once_after_the_cache_is_cleared(): void
    {
        $this->extend((new Extend\Theme())->logo($this->png('logo.png', 800, 200)));

        $path = $this->file($this->logoUrl());
        $this->app()->getContainer()->make(Repository::class)->flush();
        $this->logoUrl();

        $this->assets()->delete($path);
        $this->logoUrl();

        $this->assertFalse($this->assets()->exists($path));
    }

    /**
     * Swaps the assets disk for one that behaves as the callables say, until restored.
     */
    private function failingDisk(array $behaviour): Filesystem
    {
        $manager = $this->app()->getContainer()->make('filesystem');
        $assets = $manager->disk('flarum-assets');
        $disk = m::mock($assets);

        foreach ($behaviour as $method => $callable) {
            $disk->shouldReceive($method)->andReturnUsing($callable);
        }

        $manager->set('flarum-assets', $disk);

        return $assets;
    }

    private function restoreDisk(Filesystem $assets): void
    {
        $this->app()->getContainer()->make('filesystem')->set('flarum-assets', $assets);
    }

    #[Test]
    public function only_the_missing_files_of_a_theme_image_are_written_again(): void
    {
        $this->extend((new Extend\Theme())->favicon($this->png('icon.png', 512, 512)));

        $png = $this->file($this->faviconUrl());
        $this->assets()->delete($png);
        $this->app()->getContainer()->make(Repository::class)->flush();

        $written = [];
        $assets = $this->failingDisk(['put' => function (string $path, ...$args) use (&$written, &$assets) {
            $written[] = $path;

            return $assets->put($path, ...$args);
        }]);

        $this->faviconUrl();
        $this->restoreDisk($assets);

        $this->assertSame([$png], $written);
    }

    #[Test]
    public function a_theme_image_that_cannot_be_written_again_is_logged_and_tried_after_the_next_cache_clear(): void
    {
        $this->extend((new Extend\Theme())->logo($this->png('logo.png', 800, 200)));

        $path = $this->file($this->logoUrl());
        $this->assets()->delete($path);
        $this->app()->getContainer()->make(Repository::class)->flush();

        $log = new TestHandler();
        $this->app()->getContainer()->instance('log', new Logger('test', [$log]));
        $assets = $this->failingDisk(['put' => fn (): bool => false]);

        $this->assertNotNull($this->logoUrl());
        $this->restoreDisk($assets);
        $this->logoUrl();

        $this->assertCount(1, $log->getRecords());
        $this->assertFalse($this->assets()->exists($path));

        $this->app()->getContainer()->make(Repository::class)->flush();
        $this->logoUrl();

        $this->assertTrue($this->assets()->exists($path));
    }

    #[Test]
    public function a_disk_that_cannot_tell_whether_theme_images_are_there_is_asked_again_a_minute_later(): void
    {
        $this->extend((new Extend\Theme())->logo($this->png('logo.png', 800, 200)));

        $url = $this->logoUrl();
        $path = $this->file($url);
        $this->assets()->delete($path);
        $this->app()->getContainer()->make(Repository::class)->flush();

        $assets = $this->failingDisk(['exists' => fn (): never => throw new UnableToCheckExistence('The disk is down.')]);

        $this->assertSame($url, $this->logoUrl());
        $this->restoreDisk($assets);
        $this->logoUrl();

        $this->assertFalse($this->assets()->exists($path));

        Carbon::setTestNow(Carbon::now()->addMinutes(2));
        $this->logoUrl();

        $this->assertTrue($this->assets()->exists($path));
    }

    #[Test]
    public function an_image_that_cannot_be_drawn_is_logged_once_and_left_out(): void
    {
        file_put_contents($broken = "$this->dir/broken.png", 'not an image');

        $this->extend((new Extend\Theme())->logo($broken));

        $log = new TestHandler();
        $this->app()->getContainer()->instance('log', new Logger('test', [$log]));

        $this->assertEquals(200, $this->send($this->request('GET', '/'))->getStatusCode());
        $this->assertNull($this->logoUrl());
        $this->assertCount(1, $log->getRecords());
    }

    #[Test]
    public function emails_use_a_copy_of_a_theme_logo(): void
    {
        $this->extend((new Extend\Theme())->logo($this->png('logo.png', 800, 200)));

        $this->forum();

        $logo = $this->app()->getContainer()->make(EmailLogo::class)->resolve();

        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($this->stored($logo['url']))[2]);
        $this->assertSame([240, 60], [$logo['width'], $logo['height']]);
    }

    #[Test]
    public function the_email_logo_height_setting_applies_to_a_theme_s_email_logo(): void
    {
        $this->setting('email_logo_height', '30');

        $this->extend((new Extend\Theme())->emailLogo($this->png('email.png', 300, 100)));

        $logo = $this->app()->getContainer()->make(EmailLogo::class)->resolve();

        $this->assertSame(90, $logo['width']);
        $this->assertSame(30, $logo['height']);
    }

    #[Test]
    public function the_email_logo_height_setting_applies_to_the_copy_of_a_theme_s_logo(): void
    {
        $this->setting('email_logo_height', '30');

        $this->extend((new Extend\Theme())->logo($this->png('logo.png', 800, 200)));

        $logo = $this->app()->getContainer()->make(EmailLogo::class)->resolve();

        $this->assertSame([120, 30], [$logo['width'], $logo['height']]);
    }

    #[Test]
    public function emails_use_the_email_logo_a_theme_sets(): void
    {
        $this->extend(
            (new Extend\Theme())
                ->logo($this->svg('logo.svg'))
                ->emailLogo($this->png('email.png', 300, 100))
        );

        $this->forum();

        $logo = $this->app()->getContainer()->make(EmailLogo::class)->resolve();

        $this->assertSame([180, 60], [$logo['width'], $logo['height']]);
    }

    #[Test]
    public function an_app_icon_cannot_be_an_svg(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Extend\Theme())->appIcon($this->svg('icon.svg'));
    }

    #[Test]
    public function a_missing_file_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Extend\Theme())->logo($this->dir.'/missing.png');
    }

    private function setSetting(string $key, string $value): void
    {
        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->set($key, $value);
    }

    #[Test]
    public function a_theme_can_choose_its_images_on_each_request(): void
    {
        $sets = [
            'standard' => $this->png('standard.png', 800, 200),
            'seasonal' => $this->png('seasonal.png', 400, 200, [0, 0, 255]),
        ];

        $this->extend(
            (new Extend\Theme())->logo(fn (SettingsRepositoryInterface $settings): string => $sets[$settings->get('acme.set') ?: 'standard'])
        );

        $standard = $this->logoUrl();
        $this->assertEquals([360, 90], array_slice(getimagesizefromstring($this->stored($standard)), 0, 2));

        $this->setSetting('acme.set', 'seasonal');
        $seasonal = $this->logoUrl();

        $this->assertEquals([180, 90], array_slice(getimagesizefromstring($this->stored($seasonal)), 0, 2));
    }

    #[Test]
    public function an_image_a_callable_leaves_unset_is_the_admins_to_set(): void
    {
        $this->extend((new Extend\Theme())->logo(fn (): null => null)->appIcon($this->png('icon.png', 512, 512)));

        $file = $this->png('upload.png', 400, 100);

        $upload = $this->send(
            $this->request('POST', '/api/logo', ['authenticatedAs' => 1])
                ->withUploadedFiles(['logo' => new UploadedFile(new Stream($file), filesize($file), UPLOAD_ERR_OK, 'logo.png', 'image/png')])
        );

        $this->assertEquals(200, $upload->getStatusCode(), (string) $upload->getBody());

        $html = (string) $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]))->getBody();
        preg_match('#"themeImages":(\{[^}]*\})#', $html, $matches);

        $this->assertSame(['app_icon'], array_keys(json_decode($matches[1] ?? '{}', true)));
    }

    #[Test]
    public function a_callable_naming_a_missing_file_is_logged_and_left_out(): void
    {
        $this->extend((new Extend\Theme())->logo(fn (): string => $this->dir.'/missing.png'));

        $log = new TestHandler();
        $this->app()->getContainer()->instance('log', new Logger('test', [$log]));

        $this->assertEquals(200, $this->send($this->request('GET', '/'))->getStatusCode());
        $this->assertNull($this->logoUrl());
        $this->assertTrue($log->hasErrorThatContains('missing.png'));
    }

    #[Test]
    public function the_app_icon_background_and_svg_favicon_can_be_chosen_on_each_request(): void
    {
        $this->extend(
            (new Extend\Theme())
                ->favicon($this->png('favicon.png', 64, 64), svg: fn (): string => $this->svg('favicon.svg'))
                ->appIcon($this->png('icon.png', 512, 400), background: fn (): string => '#123456')
        );

        $apple = imagecreatefromstring($this->stored($this->forum()['appleTouchIconUrl']));

        $this->assertSame(0x123456, imagecolorat($apple, 90, 2) & 0xFFFFFF);
        $this->assertMatchesRegularExpression('#<link rel="icon" href="[^"]+\.svg" type="image/svg\+xml">#', $this->html());
    }

    #[Test]
    public function a_callable_naming_the_wrong_kind_of_image_is_logged_and_left_out(): void
    {
        $this->extend(
            (new Extend\Theme())
                ->favicon($this->png('favicon.png', 64, 64), svg: fn (): string => $this->png('not-an-svg.png', 64, 64))
                ->appIcon(fn (): string => $this->svg('icon.svg'))
        );

        $log = new TestHandler();
        $this->app()->getContainer()->instance('log', new Logger('test', [$log]));

        $this->assertDoesNotMatchRegularExpression('#<link rel="icon" href="[^"]+\.svg"#', $this->html());
        $this->assertTrue($log->hasErrorThatContains('not-an-svg.png'));
        $this->assertTrue($log->hasErrorThatContains('icon.svg'));
    }

    private function settings(): SettingsRepositoryInterface
    {
        return $this->app()->getContainer()->make(SettingsRepositoryInterface::class);
    }

    private function file(?string $url): ?string
    {
        return $url === null ? null : basename(parse_url($url, PHP_URL_PATH));
    }

    #[Test]
    public function code_reading_the_image_settings_gets_the_images_a_theme_sets(): void
    {
        $this->setting('logo_path', 'logo-admin.webp');

        $this->extend(
            (new Extend\Theme())
                ->logo($this->png('logo.png', 800, 200))
                ->logoDarkMode($this->png('logo-dark.png', 800, 200, [0, 0, 255]))
                ->favicon($this->png('favicon.png', 64, 64))
                ->emailLogo($this->png('email.png', 300, 100))
        );

        $forum = $this->forum();

        $this->assertSame($this->file($forum['logoUrl']), $this->settings()->get('logo_path'));
        $this->assertSame($this->file($forum['logoDarkModeUrl']), $this->settings()->get('logo_dark_mode_path'));
        $this->assertSame($this->file($forum['faviconUrl']), $this->settings()->get('favicon_path'));
        $this->assertSame($this->file($forum['emailLogoUrl']), $this->settings()->get(EmailLogo::PATH_KEY));
        $this->assertSame(['width' => 180, 'height' => 60], EmailLogo::displaySizeOf($this->settings()->get(EmailLogo::SIZE_KEY)));
    }

    #[Test]
    public function the_admins_images_come_back_when_a_theme_stops_setting_them(): void
    {
        $this->setting('logo_path', 'logo-admin.webp');

        $logo = $this->png('logo.png', 800, 200);
        $favicon = $this->png('favicon.png', 64, 64);

        $this->extend(
            (new Extend\Theme())
                ->logo(fn (SettingsRepositoryInterface $settings): ?string => $settings->get('acme.on') ? $logo : null)
                ->favicon(fn (SettingsRepositoryInterface $settings): ?string => $settings->get('acme.on') ? $favicon : null)
        );

        $this->setSetting('acme.on', '1');
        $this->logoUrl();
        $this->assertNotSame('logo-admin.webp', $this->settings()->get('logo_path'), 'The theme logo was not mirrored.');

        $this->setSetting('acme.on', '');
        $this->logoUrl();

        $this->assertSame('logo-admin.webp', $this->settings()->get('logo_path'));
        $this->assertNull($this->settings()->get('favicon_path'));
    }

    #[Test]
    public function a_theme_svg_logo_leaves_the_logo_setting_as_it_was(): void
    {
        $this->setting('logo_path', 'logo-admin.webp');

        $this->extend((new Extend\Theme())->logo($this->svg('logo.svg')));

        $this->forum();

        $this->assertSame('logo-admin.webp', $this->settings()->get('logo_path'));
    }

    private function seasonalLogos(): void
    {
        $sets = [
            'standard' => $this->png('standard.png', 800, 200),
            'seasonal' => $this->png('seasonal.png', 400, 200, [0, 0, 255]),
        ];

        $this->extend(
            (new Extend\Theme())->logo(fn (SettingsRepositoryInterface $settings): string => $sets[$settings->get('acme.set') ?: 'standard'])
        );
    }

    #[Test]
    public function a_replaced_image_is_kept_for_30_days(): void
    {
        $this->seasonalLogos();

        $standard = $this->file($this->logoUrl());

        $this->setSetting('acme.set', 'seasonal');
        $this->logoUrl();

        Carbon::setTestNow(Carbon::now()->addDays(29));
        $this->logoUrl();
        $this->assertTrue($this->assets()->exists($standard));

        Carbon::setTestNow(Carbon::now()->addDays(2));
        $this->logoUrl();
        $this->assertFalse($this->assets()->exists($standard));
    }

    #[Test]
    public function switching_back_uses_the_files_drawn_before(): void
    {
        $this->seasonalLogos();

        $standard = $this->logoUrl();

        $this->setSetting('acme.set', 'seasonal');
        $this->logoUrl();

        $this->assets()->delete($this->file($standard));

        $this->setSetting('acme.set', 'standard');

        $this->assertSame($standard, $this->logoUrl());
        $this->assertFalse($this->assets()->exists($this->file($standard)), 'The logo was drawn again.');
    }

    #[Test]
    public function switching_back_after_the_cache_is_cleared_draws_files_that_are_gone_again(): void
    {
        $this->seasonalLogos();

        $standard = $this->file($this->logoUrl());

        $this->setSetting('acme.set', 'seasonal');
        $this->logoUrl();

        $this->assets()->delete($standard);
        $this->app()->getContainer()->make(Repository::class)->flush();

        $this->setSetting('acme.set', 'standard');

        $this->assertSame($standard, $this->file($this->logoUrl()));
        $this->assertTrue($this->assets()->exists($standard));

        Carbon::setTestNow(Carbon::now()->addDays(31));
        $this->logoUrl();

        $this->assertTrue($this->assets()->exists($standard), 'The logo in use was taken for a retired one.');
    }

    #[Test]
    public function the_same_image_in_another_place_is_not_drawn_again(): void
    {
        $here = $this->png('logo.png', 800, 200);
        copy($here, $there = "$this->dir/copy.png");
        touch($there, time() + 60);
        clearstatcache();

        $this->extend(
            (new Extend\Theme())->logo(fn (SettingsRepositoryInterface $settings): string => $settings->get('acme.copy') ? $there : $here)
        );

        $first = $this->logoUrl();

        $this->setSetting('acme.copy', '1');

        $this->assertSame($first, $this->logoUrl());
    }
}
