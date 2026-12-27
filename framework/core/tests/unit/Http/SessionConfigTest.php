<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Http;

use Flarum\Foundation\Config;
use Flarum\Http\SessionConfig;
use Flarum\Settings\MemoryCacheSettingsRepository;
use Flarum\Settings\UninstalledSettingsRepository;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SessionConfigTest extends TestCase
{
    #[Test]
    #[DataProvider('lifetimes')]
    public function a_session_is_never_discarded_at_once(mixed $value, int $minutes)
    {
        $settings = new MemoryCacheSettingsRepository(new UninstalledSettingsRepository());
        $settings->set('session.lifetime', $value);

        $url = ['url' => 'https://flarum.test'];

        $this->assertSame($minutes, (new SessionConfig(new Config($url), $settings))->lifetime());
        $this->assertSame($minutes, (new SessionConfig(new Config($url + ['session' => ['lifetime' => $value]]), $settings))->lifetime());
    }

    #[Test]
    #[DataProvider('tokenLifetimes')]
    public function a_token_never_expires_only_when_set_to_zero(mixed $value, ?int $seconds)
    {
        $settings = new MemoryCacheSettingsRepository(new UninstalledSettingsRepository());
        $settings->set('session.tokens.session', $value);

        $url = ['url' => 'https://flarum.test'];

        $this->assertSame($seconds, (new SessionConfig(new Config($url), $settings))->tokenLifetime('session'));
        $this->assertSame($seconds, (new Config($url + ['session' => ['tokens' => ['session' => $value]]]))->accessTokenLifetime('session'));
    }

    public static function tokenLifetimes(): array
    {
        return [
            'zero' => ['0', 0],
            'part of a second' => ['0.5', null],
            'negative' => ['-5', null],
            'empty' => ['', null],
            'an hour' => ['3600', 3600],
        ];
    }

    public static function lifetimes(): array
    {
        return [
            'whole minutes' => ['45', 45],
            'part of a minute' => ['0.5', SessionConfig::DEFAULT_LIFETIME],
            'zero' => ['0', SessionConfig::DEFAULT_LIFETIME],
            'negative' => ['-5', SessionConfig::DEFAULT_LIFETIME],
            'empty' => ['', SessionConfig::DEFAULT_LIFETIME],
        ];
    }
}
