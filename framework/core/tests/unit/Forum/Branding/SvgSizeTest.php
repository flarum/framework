<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Forum\Branding;

use DOMDocument;
use Flarum\Forum\Branding\SvgSize;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SvgSizeTest extends TestCase
{
    private function svg(string $attributes): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" '.$attributes.'><rect width="100%" height="100%"/></svg>';
    }

    #[Test]
    #[DataProvider('unsized')]
    public function an_svg_without_a_size_gets_one_in_the_proportions_of_its_view_box(string $attributes, string $width, string $height = '90'): void
    {
        $document = new DOMDocument();
        $document->loadXML((new SvgSize())->fill($this->svg($attributes), 90));

        $this->assertSame($width, $document->documentElement->getAttribute('width'));
        $this->assertSame($height, $document->documentElement->getAttribute('height'));
    }

    public static function unsized(): array
    {
        return [
            'square' => ['viewBox="0 0 60 60"', '90'],
            'wide' => ['viewBox="0 0 300 60"', '450'],
            'not starting at 0' => ['viewBox="-10 -5 300 60"', '450'],
            'commas' => ['viewBox="0,0, 300 ,60"', '450'],
            'decimals' => ['viewBox="0 0 40.5 27.3"', '133.52'],
            'exponents' => ['viewBox="0 0 3e2 6E+1"', '450'],
            'percentages' => ['width="100%" height="100%" viewBox="0 0 300 60"', '450'],
            'auto' => ['width="auto" height="auto" viewBox="0 0 300 60"', '450'],
            'empty' => ['width="" height="" viewBox="0 0 300 60"', '450'],
            'a size only in its style' => ['style="width:100%;height:100%" viewBox="0 0 300 60"', '450'],
        ];
    }

    #[Test]
    #[DataProvider('untouched')]
    public function any_other_svg_is_left_as_it_is(string $svg): void
    {
        $this->assertSame($svg, (new SvgSize())->fill($svg, 90));
    }

    public static function untouched(): array
    {
        $svg = fn (string $attributes): string => "<svg xmlns='http://www.w3.org/2000/svg' $attributes/>";

        return [
            'both sizes' => [$svg('width="300" height="60" viewBox="0 0 300 60"')],
            'units' => [$svg('width="10em" height="2em" viewBox="0 0 300 60"')],
            'only a width' => [$svg('width="300" viewBox="0 0 300 60"')],
            'only a height' => [$svg('height="60px" viewBox="0 0 300 60"')],
            'a width and a percentage' => [$svg('width="300" height="100%" viewBox="0 0 300 60"')],
            'a size below 1' => [$svg('width=".5in" height=".1in" viewBox="0 0 300 60"')],
            'a calculated size' => [$svg('width="calc(60px + 20px)" viewBox="0 0 80 20"')],
            'a variable size' => [$svg('style="--w: 80px" width="var(--w)" viewBox="0 0 80 20"')],
            'a size with a percentage in it' => [$svg('width="clamp(40px, 100%, 80px)" viewBox="0 0 80 20"')],
            'no view box' => [$svg('')],
            'an empty view box' => [$svg('viewBox="0 0 0 60"')],
            'an invalid view box' => [$svg('viewBox="0 0 300"')],
            'an invalid view box origin' => [$svg('viewBox="0px 0px 300 60"')],
            'an invalid view box separator' => [$svg('viewBox="0,,0,300,60"')],
            'not XML' => ['<svg viewBox="0 0 300 60">'],
            'nothing' => [''],
            'not an SVG' => ['<html viewBox="0 0 300 60"/>'],
        ];
    }

    #[Test]
    public function the_rest_of_the_file_is_kept(): void
    {
        $svg = <<<'SVG'
<?xml version="1.0" encoding="utf-8"?>
<!-- Generator: Adobe Illustrator -->
<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [
<!ENTITY ns_extend "http://ns.adobe.com/Extensibility/1.0/">
]>
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 60"%s><style><![CDATA[ g > text { fill: red } ]]></style><g><text>Café</text></g></svg>

SVG;

        $this->assertSame(sprintf($svg, ' width="450" height="90"'), (new SvgSize())->fill(sprintf($svg, ''), 90));
    }
}
