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

    /**
     * Black bitmaps one after the other, which ImageMagick reads as one image
     * with that many frames.
     *
     * @param array<array{int, int}> $sizes
     */
    public static function bitmaps(array $sizes): string
    {
        $bitmaps = [];
        $length = 0;

        foreach ($sizes as $i => [$width, $height]) {
            // ImageMagick refuses a bitmap with its pixels at the same offset as the one before.
            $padding = str_repeat("\x00", $i);
            $pixels = str_repeat("\x00", (($width + 31) >> 5) * 4 * $height);
            $bitmaps[] = [
                pack('V2', 0, 62 + $i).pack('V3v2V6', 40, $width, $height, 1, 1, 0, strlen($pixels), 0, 0, 2, 2),
                "\x00\x00\x00\x00\xff\xff\xff\x00".$padding.$pixels,
            ];
            $length += 62 + $i + strlen($pixels);
        }

        // Each one gives the size of the whole file.
        return implode(array_map(fn (array $bitmap): string => 'BM'.pack('V', $length).$bitmap[0].$bitmap[1], $bitmaps));
    }

    /**
     * Pages of one black pixel, which all share the same data.
     */
    public static function tiff(int $pages): string
    {
        $tiff = "II*\x00".pack('V', 10)."\x00\x00";

        for ($page = 1; $page <= $pages; $page++) {
            $tags = [[256, 1], [257, 1], [258, 1], [259, 1], [262, 1], [273, 8], [277, 1], [278, 1], [279, 1]];
            $tiff .= pack('v', count($tags));

            foreach ($tags as [$tag, $value]) {
                $tiff .= pack('v2V2', $tag, 4, 1, $value);
            }

            $tiff .= pack('V', $page < $pages ? strlen($tiff) + 4 : 0);
        }

        return $tiff;
    }
}
