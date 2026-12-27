<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\fixtures;

class AnimatedImages
{
    /**
     * The image data is always that of a single pixel, whatever the frame size.
     */
    public static function gif(int $width, int $height, int $frames, int $frameWidth = 1, int $frameHeight = 1): string
    {
        return self::assemble($width, $height, array_fill(0, $frames, self::frame($frameWidth, $frameHeight)));
    }

    /**
     * @param string[] $blocks
     */
    public static function assemble(int $width, int $height, array $blocks): string
    {
        return 'GIF89a'.pack('v2', $width, $height)."\x80\x00\x00\xff\x00\x00\x00\x00\x00".implode($blocks).';';
    }

    public static function frame(int $width = 1, int $height = 1): string
    {
        return "\x21\xf9\x04\x04\x0a\x00\x00\x00".','.pack('v4', 0, 0, $width, $height)."\x00\x02\x02\x44\x01\x00";
    }
}
