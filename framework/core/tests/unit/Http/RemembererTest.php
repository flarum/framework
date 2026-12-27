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
    protected Container $previousContainer;

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);

        parent::tearDown();
    }

    protected function rememberer(array $session = [], string $class = Rememberer::class): Rememberer
    {
        $config = new Config(['url' => 'http://flarum.test', 'session' => $session]);
        $sessionConfig = new SessionConfig($config, new UninstalledSettingsRepository());

        // Token lifetimes are resolved through the container.
        $this->previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance(SessionConfig::class, $sessionConfig);
        Container::setInstance($container);

        return new $class(new CookieFactory($config), $sessionConfig);
    }

    protected function token(string $class): RememberAccessToken
    {
        $token = new $class;
        $token->token = 'a-remember-token';

        return $token;
    }

    #[Test]
    public function remember_cookie_uses_the_default_token_lifetime()
    {
        $response = $this->rememberer()->remember(
            new EmptyResponse(),
            $this->token(RememberAccessToken::class)
        );

        $cookie = FigResponseCookies::get($response, 'flarum_remember');

        $this->assertEquals('a-remember-token', $cookie->getValue());
        $this->assertEquals(5 * 365 * 24 * 60 * 60, $cookie->getMaxAge());
    }

    #[Test]
    public function remember_cookie_uses_a_subclass_lifetime()
    {
        $response = $this->rememberer()->remember(
            new EmptyResponse(),
            $this->token(ShortLivedRememberAccessToken::class)
        );

        $this->assertEquals(
            7 * 24 * 60 * 60,
            FigResponseCookies::get($response, 'flarum_remember')->getMaxAge()
        );
    }

    #[Test]
    public function remember_cookie_uses_the_configured_lifetime_of_a_subclass()
    {
        $response = $this->rememberer(['tokens' => ['session_remember_short' => 3600]])->remember(
            new EmptyResponse(),
            $this->token(ShortLivedRememberAccessToken::class)
        );

        $this->assertEquals(3600, FigResponseCookies::get($response, 'flarum_remember')->getMaxAge());
    }

    #[Test]
    public function remember_cookie_expires_on_close_when_configured()
    {
        $response = $this->rememberer(['cookie_expires_on_close' => true])->remember(
            new EmptyResponse(),
            $this->token(ShortLivedRememberAccessToken::class)
        );

        $cookie = FigResponseCookies::get($response, 'flarum_remember');

        $this->assertEquals('a-remember-token', $cookie->getValue());
        $this->assertEquals(0, $cookie->getMaxAge());
    }

    #[Test]
    public function remember_cookie_outlives_the_browser_for_a_token_that_never_expires()
    {
        $response = $this->rememberer()->remember(
            new EmptyResponse(),
            $this->token(NeverExpiringRememberAccessToken::class)
        );

        $this->assertEquals(
            5 * 365 * 24 * 60 * 60,
            FigResponseCookies::get($response, 'flarum_remember')->getMaxAge()
        );
    }

    #[Test]
    public function remember_cookie_outlives_the_browser_when_the_site_configures_no_expiry()
    {
        $response = $this->rememberer(['tokens' => ['session_remember' => 0]])->remember(
            new EmptyResponse(),
            $this->token(RememberAccessToken::class)
        );

        $this->assertEquals(
            5 * 365 * 24 * 60 * 60,
            FigResponseCookies::get($response, 'flarum_remember')->getMaxAge()
        );
    }

    #[Test]
    public function an_override_of_the_cookie_lifetime_sets_it_for_cores_token()
    {
        $response = $this->rememberer([], HourLongRememberer::class)->remember(
            new EmptyResponse(),
            $this->token(RememberAccessToken::class)
        );

        $this->assertEquals(3600, FigResponseCookies::get($response, 'flarum_remember')->getMaxAge());
    }

    #[Test]
    public function an_override_of_the_cookie_lifetime_leaves_a_token_subclass_its_own()
    {
        $response = $this->rememberer([], HourLongRememberer::class)->remember(
            new EmptyResponse(),
            $this->token(ShortLivedRememberAccessToken::class)
        );

        $this->assertEquals(7 * 24 * 60 * 60, FigResponseCookies::get($response, 'flarum_remember')->getMaxAge());
    }

    #[Test]
    public function an_override_returning_zero_outlives_the_browser()
    {
        $response = $this->rememberer([], NeverExpiringRememberer::class)->remember(
            new EmptyResponse(),
            $this->token(RememberAccessToken::class)
        );

        $this->assertEquals(5 * 365 * 24 * 60 * 60, FigResponseCookies::get($response, 'flarum_remember')->getMaxAge());
    }

    #[Test]
    public function an_override_returning_null_keeps_every_remember_cookie_to_the_session()
    {
        $response = $this->rememberer([], SessionOnlyRememberer::class)->remember(
            new EmptyResponse(),
            $this->token(ShortLivedRememberAccessToken::class)
        );

        $cookie = FigResponseCookies::get($response, 'flarum_remember');

        $this->assertEquals('a-remember-token', $cookie->getValue());
        $this->assertEquals(0, $cookie->getMaxAge());
    }

    public static function neverExpiringTokens(): array
    {
        return [
            'core token without a configured expiry' => [DayLongRememberer::class, RememberAccessToken::class],
            'core token with an override returning zero' => [DayLongZeroRememberer::class, RememberAccessToken::class],
            'token subclass' => [DayLongRememberer::class, NeverExpiringRememberAccessToken::class],
        ];
    }

    #[Test]
    #[DataProvider('neverExpiringTokens')]
    public function a_subclass_can_change_the_cookie_lifetime_for_tokens_that_never_expire(string $rememberer, string $token)
    {
        $response = $this->rememberer(['tokens' => ['session_remember' => 0]], $rememberer)->remember(
            new EmptyResponse(),
            $this->token($token)
        );

        $this->assertEquals(24 * 60 * 60, FigResponseCookies::get($response, 'flarum_remember')->getMaxAge());
    }
}

class NeverExpiringRememberer extends Rememberer
{
    protected function cookieLifetime(): ?int
    {
        return 0;
    }
}

class HourLongRememberer extends Rememberer
{
    protected function cookieLifetime(): ?int
    {
        return 3600;
    }
}

class SessionOnlyRememberer extends Rememberer
{
    protected function cookieLifetime(): ?int
    {
        return null;
    }
}

class DayLongRememberer extends Rememberer
{
    public const int NEVER_EXPIRING_COOKIE_LIFETIME = 24 * 60 * 60;
}

class DayLongZeroRememberer extends NeverExpiringRememberer
{
    public const int NEVER_EXPIRING_COOKIE_LIFETIME = 24 * 60 * 60;
}

class NeverExpiringRememberAccessToken extends RememberAccessToken
{
    public static string $type = 'session_remember_forever';

    protected static int $lifetime = 0;
}

class ShortLivedRememberAccessToken extends RememberAccessToken
{
    public static string $type = 'session_remember_short';

    protected static int $lifetime = 7 * 24 * 60 * 60;
}
