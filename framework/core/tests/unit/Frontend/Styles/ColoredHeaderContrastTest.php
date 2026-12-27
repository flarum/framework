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
use Less_Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ColoredHeaderContrastTest extends TestCase
{
    protected const PRIMARIES = [
        'default' => '#536F90',
        'Flarum orange' => '#E7672E',
        'green' => '#00A000',
        'olive' => '#6A9C2E',
        'grey' => '#777777',
        'mid grey' => '#7C7C7C',
        'yellow' => '#F1C40F',
        'pale pink' => '#F8D7DA',
        'white' => '#FFFFFF',
        'black' => '#000000',
    ];

    protected const COLORED = [
        'light' => ['[data-colored-header=true][data-theme^=light]'],
        'light-hc' => ['[data-colored-header=true][data-theme^=light]', '[data-colored-header=true][data-theme=light-hc]'],
        'dark' => ['[data-colored-header=true][data-theme^=dark]'],
        'dark-hc' => ['[data-colored-header=true][data-theme^=dark]', '[data-colored-header=true][data-theme=dark-hc]'],
    ];

    /** @var array<string, CompiledColors> */
    protected static array $compiled = [];

    public static function headers(): iterable
    {
        foreach (array_keys(self::PRIMARIES) as $primary) {
            foreach (array_keys(CompiledColors::SCHEMES) as $scheme) {
                yield "$primary, $scheme" => [$primary, $scheme];
            }
        }
    }

    #[Test]
    #[DataProvider('headers')]
    public function the_text_is_whichever_contrasts_better(string $primary, string $scheme): void
    {
        $colours = $this->compiled($primary);
        $local = $this->coloredHeader($colours, $scheme);
        $background = $colours->colour($scheme, 'var(--header-bg)', $local);

        $best = max(
            CompiledColors::contrast($colours->colour($scheme, 'var(--text-on-dark)', $local), $background),
            CompiledColors::contrast($colours->colour($scheme, 'var(--text-on-light)', $local), $background),
        );

        foreach (['--header-color', '--header-colored-color'] as $variable) {
            $this->assertEqualsWithDelta($best, CompiledColors::contrast($colours->colour($scheme, "var($variable)", $local), $background), 0.001, $variable);
        }
    }

    public static function highContrastHeaders(): iterable
    {
        foreach (array_keys(self::PRIMARIES) as $primary) {
            foreach (['light-hc', 'dark-hc'] as $scheme) {
                yield "$primary, $scheme" => [$primary, $scheme];
            }
        }
    }

    #[Test]
    #[DataProvider('highContrastHeaders')]
    public function the_high_contrast_controls_are_the_text_colour(string $primary, string $scheme): void
    {
        $colours = $this->compiled($primary);
        $local = $this->coloredHeader($colours, $scheme);
        $text = $colours->colour($scheme, 'var(--header-color)', $local);

        $this->assertContains($text, [[0, 0, 0, 1], [255, 255, 255, 1]]);
        $this->assertEquals($text, $colours->colour($scheme, 'var(--header-control-color)', $local));
        $this->assertEquals($text, $colours->colour($scheme, 'var(--header-colored-control-color)', $local));
    }

    #[Test]
    #[DataProvider('headers')]
    public function the_control_fill_shows_and_keeps_the_controls_readable(string $primary, string $scheme): void
    {
        $colours = $this->compiled($primary);
        $local = $this->coloredHeader($colours, $scheme);
        $background = $colours->colour($scheme, 'var(--header-bg)', $local);
        $fill = $colours->colour($scheme, 'var(--header-control-bg)', $local);
        $control = $colours->colour($scheme, 'var(--header-control-color)', $local);

        $this->assertGreaterThanOrEqual(1.1, CompiledColors::contrast($fill, $background), 'The fill shows on the header');
        // Near white or black the fill has to move towards the controls; it
        // still keeps them at the 3:1 WCAG asks of interface components.
        $this->assertGreaterThanOrEqual(min(CompiledColors::contrast($control, $background), 3), CompiledColors::contrast($control, $fill) + 0.001);
    }

    #[Test]
    #[DataProvider('headers')]
    public function a_focused_field_keeps_the_header_text_colour(string $primary, string $scheme): void
    {
        $colours = $this->withApp($primary);
        $local = array_merge($this->coloredHeader($colours, $scheme), $colours->declarations('[data-colored-header=true] .App-header'));
        $focused = $colours->declarations('[data-colored-header=true] .App-header .FormControl:focus');

        $text = $colours->colour($scheme, $focused['color'], $local);

        $this->assertEquals($colours->colour($scheme, 'var(--header-color)', $local), $text);
        $this->assertGreaterThanOrEqual(3, CompiledColors::contrast($text, $colours->colour($scheme, $focused['background'], $local)));
    }

    #[Test]
    public function the_text_follows_a_theme_header_background(): void
    {
        $css = $this->css('@primary-color: #FFFFFF; @header-bg-colored-light: #181818;');

        $this->assertMatchesRegularExpression('/\[data-colored-header=true\]\[data-theme\^=light\]\s*\{[^}]*--header-color:\s*#fff(fff)?;/i', $css);
    }

    #[Test]
    public function the_fill_follows_a_theme_text_colour(): void
    {
        $css = $this->css('@primary-color: #536F90; @header-bg-colored-light: #777777; @header-color-colored-light: #000000;');

        $this->assertMatchesRegularExpression('/\[data-colored-header=true\]\[data-theme\^=light\]\s*\{[^}]*--header-control-bg:\s*#929292;/i', $css);
    }

    #[Test]
    public function text_colours_less_cannot_measure_still_compile(): void
    {
        $css = $this->css('@primary-color: #536F90; @text-on-dark: ~"var(--theme-on-dark)"; @text-on-light: ~"var(--theme-on-light)";');

        $this->assertMatchesRegularExpression('/--header-color:\s*var\(--theme-on-dark\)/', $css);
    }

    /**
     * @return array<string, string>
     */
    protected function coloredHeader(CompiledColors $colours, string $scheme): array
    {
        return array_merge(...array_map(fn (string $selector): array => $colours->declarations($selector), self::COLORED[$scheme]));
    }

    protected function compiled(string $primary): CompiledColors
    {
        return self::$compiled[$primary] ??= new CompiledColors(self::PRIMARIES[$primary], '#536F90', files: []);
    }

    protected function withApp(string $primary): CompiledColors
    {
        return self::$compiled["$primary with App"] ??= new CompiledColors(self::PRIMARIES[$primary], '#536F90', files: ['Avatar.less', 'Button.less', 'App.less']);
    }

    protected function css(string $overrides): string
    {
        $common = realpath(__DIR__.'/../../../../less/common');

        $parser = new Less_Parser(['compress' => false, 'strictMath' => false, 'import_dirs' => [$common => '']]);
        $parser->parse('@import "variables.less"; @import "mixins.less";'.$overrides.'@import "root.less";', $common.'/colours-test.less');

        return $parser->getCss();
    }
}
