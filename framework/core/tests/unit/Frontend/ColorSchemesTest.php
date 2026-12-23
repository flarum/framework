<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Frontend;

use Flarum\Frontend\ColorSchemes;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\unit\TestCase;
use Flarum\User\User;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ColorSchemesTest extends TestCase
{
    private function schemes(string $default, bool $allow = true, mixed $disabled = '[]'): ColorSchemes
    {
        $values = ['color_scheme' => $default, 'allow_user_color_scheme' => $allow ? '1' : '0', 'disabled_color_schemes' => $disabled];

        $settings = m::mock(SettingsRepositoryInterface::class);
        $settings->shouldReceive('get')->andReturnUsing(fn (string $key) => $values[$key] ?? null);

        return new ColorSchemes($settings);
    }

    private function user(?string $preference): User
    {
        $user = m::mock(User::class);
        $user->shouldReceive('getPreference')->with('colorScheme')->andReturn($preference);

        return $user;
    }

    public static function disabledSchemes(): array
    {
        return [
            'nothing turned off' => ['light', true, '[]', []],
            'a scheme turned off' => ['light', true, '["dark-hc"]', ['dark-hc']],
            'the default stays available' => ['light', true, '["light","light-hc"]', ['light-hc']],
            'auto needs both light and dark' => ['light', true, '["dark"]', ['dark', 'auto']],
            'auto needs both, whatever the default' => ['sepia', true, '["light"]', ['light', 'auto']],
            'auto as the default keeps light and dark' => ['auto', true, '["light","dark","dark-hc"]', ['dark-hc']],
            'users have no choice' => ['auto', false, '["dark-hc"]', []],
            'not a list' => ['light', true, 'nonsense', []],
            'an object' => ['light', true, '{"scheme":"dark"}', []],
            'not all strings' => ['light', true, '[1,null,["dark"],"dark-hc"]', ['dark-hc']],
            'never saved' => ['light', true, null, []],
        ];
    }

    #[Test]
    #[DataProvider('disabledSchemes')]
    public function it_works_out_what_is_turned_off(string $default, bool $allow, mixed $stored, array $expected): void
    {
        $this->assertSame($expected, $this->schemes($default, $allow, $stored)->disabled());
    }

    public static function userSchemes(): array
    {
        return [
            'never chose' => ['light', true, '[]', 'auto', 'light'],
            'no preference' => ['light', true, '[]', null, 'light'],
            'chose a scheme' => ['light', true, '[]', 'dark', 'dark'],
            'chose an extension scheme' => ['light', true, '[]', 'sepia', 'sepia'],
            'chose to follow the system' => ['light', true, '[]', 'system', 'auto'],
            'chose a scheme since turned off' => ['light', true, '["dark"]', 'dark', 'light'],
            'chose to follow the system, since turned off' => ['light', true, '["dark"]', 'system', 'light'],
            'users have no choice' => ['light', false, '[]', 'dark', 'light'],
        ];
    }

    #[Test]
    #[DataProvider('userSchemes')]
    public function it_works_out_what_a_user_gets(string $default, bool $allow, string $disabled, ?string $preference, string $expected): void
    {
        $this->assertSame($expected, $this->schemes($default, $allow, $disabled)->for($this->user($preference)));
    }
}
