<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Frontend\Styles;

use Flarum\Testing\CompiledColors;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Buttons on a coloured background (the `.light-contents()` mixin) are shaded
 * for keyboard focus only, as they are on a plain background: a mouse click
 * focuses a button too, and must not leave it looking selected.
 */
class LightContentsButtonFocusTest extends TestCase
{
    protected static ?CompiledColors $compiled = null;

    public static function containers(): iterable
    {
        yield 'coloured header' => ['[data-colored-header=true] .App-header'];
        yield 'coloured drawer' => ['[data-colored-header=true] .App-drawer'];
        yield 'user card' => ['.UserCard'];
    }

    #[Test]
    #[DataProvider('containers')]
    public function focus_alone_does_not_shade_a_button(string $container): void
    {
        $this->assertSame([], $this->compiled()->declarations("$container .Button:focus"));
    }

    #[Test]
    #[DataProvider('containers')]
    public function keyboard_focus_shades_a_button_like_its_other_active_states(string $container): void
    {
        $shaded = $this->compiled()->declarations("$container .Button:active");

        $this->assertArrayHasKey('background', $shaded);
        $this->assertNotSame($this->compiled()->declarations("$container .Button")['background'], $shaded['background']);

        foreach ([' .Button:focus-visible', ' .Button.focus', ' .Button.active', ' .open > .Dropdown-toggle.Button'] as $state) {
            $this->assertSame($shaded, $this->compiled()->declarations($container.$state), $state);
        }
    }

    protected function compiled(): CompiledColors
    {
        return self::$compiled ??= new CompiledColors('#536F90', '#536F90', files: ['Avatar.less', 'Button.less', 'App.less', '../forum/UserCard.less']);
    }
}
