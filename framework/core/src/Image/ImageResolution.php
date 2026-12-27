<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Image;

/**
 * What an image counts towards the maximum resolution: its pixels, over all of
 * its frames. Read from the structure of the file without decoding it, so an
 * upload can be refused before a decoder allocates memory for every frame.
 *
 * @example
 * $resolution = ImageResolution::of($contents);
 *
 * if ($resolution === null || $resolution->pixels > 24_000_000) {
 *     // Refuse the upload.
 * }
 */
final readonly class ImageResolution
{
    /**
     * What a frame of an animation counts as at least: however small it is,
     * decoding and encoding it takes memory of its own.
     */
    public const MIN_FRAME_PIXELS = 200 * 200;

    /**
     * @param int $frames How many frames the image has: 1 for a still image.
     * @param int|float $pixels Its pixels over all of its frames, each frame of an
     *     animation counting as at least the whole canvas and MIN_FRAME_PIXELS.
     *     A float beyond the integer range.
     */
    private function __construct(
        public int $frames,
        public int|float $pixels
    ) {
    }

    /**
     * Null when the contents are not an image, or one without a size.
     */
    public static function of(string $contents): ?self
    {
        $info = @getimagesizefromstring($contents);

        if ($info === false || $info[0] === 0 || $info[1] === 0) {
            return null;
        }

        $canvas = $info[0] * $info[1];

        return match ($info[2]) {
            IMAGETYPE_GIF => self::ofGif($contents, $canvas),
            IMAGETYPE_WEBP => self::fromFrames(self::webpFrames($contents), $canvas),
            default => self::fromFrames([], $canvas),
        };
    }

    /**
     * Decoders disagree on extension blocks of an irregular size: ImageMagick
     * follows the sizes the file gives, intervention/gif assumes the usual ones
     * for the two extensions it interprets. Takes whichever counts for more.
     */
    private static function ofGif(string $gif, int $canvas): self
    {
        $asDeclared = self::fromFrames(self::gifFrames($gif, false), $canvas);
        $asUsual = self::fromFrames(self::gifFrames($gif, true), $canvas);

        return $asUsual->pixels > $asDeclared->pixels ? $asUsual : $asDeclared;
    }

    /**
     * @param int[] $frames The size of each frame in pixels.
     */
    private static function fromFrames(array $frames, int|float $canvas): self
    {
        if (count($frames) <= 1) {
            return new self(1, max([$canvas, ...$frames]));
        }

        // Decoders draw every frame on the whole canvas.
        $minimum = max($canvas, self::MIN_FRAME_PIXELS);

        return new self(count($frames), array_sum(array_map(fn (int $pixels): int|float => max($pixels, $minimum), $frames)));
    }

    /**
     * @see https://www.w3.org/Graphics/GIF/spec-gif89a.txt
     *
     * @return int[] The size of each frame in pixels.
     */
    private static function gifFrames(string $gif, bool $assumeUsualSizes): array
    {
        $frames = [];
        $length = strlen($gif);
        $position = 13 + self::colorTableLength($gif, 10);

        // Anything between blocks is skipped, as ImageMagick does.
        while (($position += strcspn($gif, ',!;', $position)) < $length && $gif[$position] !== ';') {
            if ($gif[$position] === '!') {
                $position = match (true) {
                    $assumeUsualSizes && substr($gif, $position + 1, 1) === "\xf9" => $position + 8,
                    $assumeUsualSizes && substr($gif, $position + 1, 13) === "\xff\x0bNETSCAPE2.0" => $position + 19,
                    default => self::afterSubBlocks($gif, $position + 2),
                };

                continue;
            }

            if ($position + 10 > $length) {
                break;
            }

            ['width' => $width, 'height' => $height] = unpack('vwidth/vheight', $gif, $position + 5);
            $frames[] = $width * $height;

            // The descriptor, color table and code size byte come before the data.
            $position = self::afterSubBlocks($gif, $position + 11 + self::colorTableLength($gif, $position + 9));
        }

        return $frames;
    }

    private static function colorTableLength(string $gif, int $flagsPosition): int
    {
        $flags = ord($gif[$flagsPosition] ?? "\0");

        return $flags & 0x80 ? 3 * (2 << ($flags & 0x07)) : 0;
    }

    private static function afterSubBlocks(string $gif, int $position): int
    {
        while (($size = ord($gif[$position] ?? "\0")) > 0) {
            $position += $size + 1;
        }

        return $position + 1;
    }

    /**
     * @see https://developers.google.com/speed/webp/docs/riff_container#animation
     *
     * @return int[] A zero for each frame: none can be larger than the canvas.
     */
    private static function webpFrames(string $webp): array
    {
        $frames = [];
        $end = min(strlen($webp), 8 + unpack('V', $webp, 4)[1]);
        $position = 12;

        while ($position + 8 <= $end) {
            if (substr($webp, $position, 4) === 'ANMF') {
                $frames[] = 0;
                // Only past the frame's header: libwebp reads the chunks inside
                // a frame one by one, whatever size the frame declares.
                $position += 24;

                continue;
            }

            $size = unpack('V', $webp, $position + 4)[1];
            $position += 8 + $size + ($size & 1);
        }

        return $frames;
    }
}
