<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Http;

use Dflydev\FigCookies\FigResponseCookies;
use Flarum\Foundation\Config;
use Flarum\Http\CookieFactory;
use Flarum\Http\RememberAccessToken;
use Flarum\Http\Rememberer;
use Flarum\Http\SessionConfig;
use Flarum\Settings\UninstalledSettingsRepository;
use Flarum\Testing\unit\TestCase;
use Illuminate\Container\Container;
use Laminas\Diactoros\Response\EmptyResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class RemembererTest extends TestCase
{
    protected function tearDown(): void
    {
        Container::setInstance(null);

        parent::tearDown();
    }

    public static function cookieLifetimes(): array
    {
        $hour = 60 * 60;
        $day = 24 * $hour;

        return [
            'token subclass that never expires' => [Rememberer::class, ['tokens' => ['session_remember_short' => 0]], ShortLivedRememberAccessToken::class, 5 * 365 * $day],
            'expires on close' => [Rememberer::class, ['cookie_expires_on_close' => true], ShortLivedRememberAccessToken::class, 0],
            'overridden lifetime' => [HourLongRememberer::class, [], RememberAccessToken::class, $hour],
            'overridden lifetime with a token subclass' => [HourLongRememberer::class, [], ShortLivedRememberAccessToken::class, 7 * $day],
            'overridden lifetime of zero' => [NeverExpiringRememberer::class, [], RememberAccessToken::class, 5 * 365 * $day],
            'overridden lifetime for tokens that never expire' => [DayLongRememberer::class, ['tokens' => ['session_remember' => 0]], RememberAccessToken::class, $day],
        ];
    }

    #[Test]
    #[DataProvider('cookieLifetimes')]
    public function the_remember_cookie_lasts_as_long_as_its_token(string $rememberer, array $session, string $token, int $maxAge)
    {
        $config = new Config(['url' => 'http://flarum.test', 'session' => $session]);
        $sessionConfig = new SessionConfig($config, new UninstalledSettingsRepository());

        // Token lifetimes are resolved through the container.
        Container::setInstance($container = new Container());
        $container->instance(SessionConfig::class, $sessionConfig);

        $response = (new $rememberer(new CookieFactory($config), $sessionConfig))->remember(new EmptyResponse(), (new $token)->forceFill(['token' => 'remembered']));

        $this->assertEquals($maxAge, FigResponseCookies::get($response, 'flarum_remember')->getMaxAge());
    }
}

class HourLongRememberer extends Rememberer
{
    protected function cookieLifetime(): ?int
    {
        return 60 * 60;
    }
}

class NeverExpiringRememberer extends Rememberer
{
    protected function cookieLifetime(): ?int
    {
        return 0;
    }
}

class DayLongRememberer extends Rememberer
{
    public const int NEVER_EXPIRING_COOKIE_LIFETIME = 24 * 60 * 60;
}

class ShortLivedRememberAccessToken extends RememberAccessToken
{
    public static string $type = 'session_remember_short';

    protected static int $lifetime = 7 * 24 * 60 * 60;
}
