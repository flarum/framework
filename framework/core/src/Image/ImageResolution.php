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
 * Counts the frames of GIF, WebP and BMP files. Others are taken for a single
 * image, though ImageMagick decodes every page of a TIFF and layer of a PSD:
 * refuse the types you don't expect by their contents, not by what the browser says.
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

    private const MAX_GIF_CODE_BITS = 12;

    /**
     * Signatures ImageMagick looks for past the start of a file. One of these can
     * make it decode what starts like a GIF or JPEG as a DICOM, say.
     *
     * @see https://github.com/ImageMagick/ImageMagick6/blob/6.9.11-60/magick/magic.c
     */
    private const LATER_SIGNATURES = '/^(?:'
        .'BM..(?:ftyp|\xe0\xa5)'
        .'|.{6}%!PS'
        .'|(?!RIFF).{8}WEBP'
        .'|.{8}(?:ILBM|.?rorient:|.srcdocid:)'
        .'|.{21}version: MIL-STD-1840'
        .'|.{40} EMF\x00\x00\x01\x00'
        .'|.{60}vIMGView'
        .'|.{128}DICM'
        .'|.{522}\x00\x11\x02\xff\x0c\x00'
        .'|.{2048}PCD_'
        .')/s';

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
     * Null when the contents are not an image or have no size, and when decoders
     * may disagree on what they are. Other damage goes unnoticed: a resolution
     * doesn't mean that the image can be decoded.
     */
    public static function of(string $contents): ?self
    {
        $info = @getimagesizefromstring($contents);

        if ($info === false || $info[0] === 0 || $info[1] === 0 || preg_match(self::LATER_SIGNATURES, $contents)) {
            return null;
        }

        $canvas = $info[0] * $info[1];

        return match ($info[2]) {
            IMAGETYPE_GIF => self::ofGif($contents, $canvas),
            IMAGETYPE_JPEG => self::ofJpeg($contents, $canvas),
            IMAGETYPE_PNG => self::ofPng($contents, $info[0], $info[1]),
            IMAGETYPE_BMP => self::ofBmp($contents, $canvas),
            IMAGETYPE_WEBP => self::fromFrames(self::webpFrames($contents), $canvas),
            default => self::fromFrames([], $canvas),
        };
    }

    /**
     * Decoders disagree on irregular GIFs: ImageMagick follows the sizes the
     * file gives and has quirks of its own, intervention/gif assumes the usual
     * sizes for the two extensions it interprets. Takes whichever counts for most.
     */
    private static function ofGif(string $gif, int|float $canvas): ?self
    {
        // getimagesize() accepts any version, ImageMagick then looks for other signatures.
        if (! preg_match('/^GIF8[79]a/', $gif)) {
            return null;
        }

        $dataEnds = [];
        $largest = null;

        foreach ([
            self::gifFrames($gif, false),
            self::gifFrames($gif, true),
            self::gifFramesInImageMagick($gif, false, $dataEnds),
            self::gifFramesInImageMagick($gif, true, $dataEnds),
        ] as $frames) {
            if ($frames === null) {
                return null;
            }

            $resolution = self::fromFrames($frames, $canvas);

            if ($largest === null || $resolution->pixels > $largest->pixels) {
                $largest = $resolution;
            }
        }

        return $largest;
    }

    /**
     * getimagesize() and decoders can disagree on which frame header of a JPEG
     * is the first, so this takes the largest size of any in the file.
     *
     * @see https://www.w3.org/Graphics/JPEG/itu-t81.pdf (B.2.2)
     */
    private static function ofJpeg(string $jpeg, int|float $canvas): self
    {
        // The length of the header, which its number of components determines,
        // then the bits per sample, height, width and number of components.
        // libjpeg allows for up to 10.
        $header = '/\xff[\xc0-\xc3\xc5-\xc7\xc9-\xcb\xcd-\xcf](?=\x00(?:'
            .implode('|', array_map(fn (int $components): string => sprintf('\x%02x.{5}\x%02x', 8 + 3 * $components, $components), range(1, 10)))
            .'))/s';
        $offset = 0;

        while (preg_match($header, $jpeg, $match, PREG_OFFSET_CAPTURE, $offset)) {
            ['height' => $height, 'width' => $width] = unpack('nheight/nwidth', $jpeg, $match[0][1] + 5);
            $canvas = max($canvas, $width * $height);
            $offset = $match[0][1] + 2;
        }

        return self::fromFrames([], $canvas);
    }

    /**
     * ImageMagick stores the size of an image's canvas in chunks of its own, and
     * the canvas is what Intervention Image ends up with.
     *
     * @see https://github.com/ImageMagick/ImageMagick/blob/7.1.1-43/coders/png.c
     */
    private static function ofPng(string $png, int|float $width, int|float $height): ?self
    {
        // getimagesize() reads the first chunk as the header, whichever it is.
        if (substr($png, 12, 4) !== 'IHDR') {
            return null;
        }

        $pixels = $width * $height;
        $offset = 0;

        // The last byte of vpAg is the unit: ImageMagick ignores any but pixels.
        while (preg_match('/\x00{3}(?:\x10caNv(?=.{8})|\x09vpAg(?=.{8}\x00))/s', $png, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $match[0][1] + 8;
            $canvas = unpack('Nwidth/Nheight', $png, $offset);
            // Zero stands for the image's own width or height.
            $pixels = max($pixels, ($canvas['width'] ?: $width) * ($canvas['height'] ?: $height));
        }

        return self::fromFrames([], $pixels);
    }

    /**
     * ImageMagick decodes every bitmap in a file. The next one can be anywhere
     * after the last, so this takes whatever looks like the header of one.
     *
     * @see https://github.com/ImageMagick/ImageMagick/blob/7.1.1-43/coders/bmp.c
     */
    private static function ofBmp(string $bmp, int|float $canvas): ?self
    {
        // It decodes an embedded JPEG or PNG at the size that one declares.
        if (preg_match('/(?i:BM|CI).{12}[\x10-\x7c]\x00{3}.{12}[\x04\x05]\x00{3}/s', $bmp)) {
            return null;
        }

        // The size of the header, 12 bytes with a 16-bit width and height or else
        // up to 124 with 32-bit ones, then a single plane of 1 to 64 bits a pixel.
        $header = '/(?i:BM|CI)(?=.{12}(?:\x0c\x00{3}(?<short>.{4})|[\x00-\x0b\x0d-\x7c]\x00{3}(?<long>.{8}))\x01\x00[\x01\x04\x08\x10\x18\x20\x40]\x00)/s';
        $frames = [$canvas];
        $offset = 2;

        while (preg_match($header, $bmp, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset)) {
            $offset = $match[0][1] + 2;
            [$width, $height] = $match['short'][0] !== null
                ? array_map(fn (int $size): int => self::signed($size, 16), array_values(unpack('v2', $match['short'][0])))
                : array_map(fn (int $size): int => self::signed($size, 32), array_values(unpack('V2', $match['long'][0])));

            if ($width > 0 && $height !== 0) {
                $frames[] = $width * abs($height);
            }
        }

        return self::fromFrames($frames, $canvas);
    }

    private static function signed(int $value, int $bits): int
    {
        return $value >= 2 ** ($bits - 1) ? (int) ($value - 2 ** $bits) : $value;
    }

    /**
     * @param array<int|float> $frames The size of each frame in pixels.
     */
    private static function fromFrames(array $frames, int|float $canvas): self
    {
        if (count($frames) <= 1) {
            return new self(1, max([$canvas, ...$frames]));
        }

        // Decoders draw every frame on the whole canvas.
        $minimum = max($canvas, self::MIN_FRAME_PIXELS);

        return new self(count($frames), array_sum(array_map(fn (int|float $pixels): int|float => max($pixels, $minimum), $frames)));
    }

    /**
     * @see https://www.w3.org/Graphics/GIF/spec-gif89a.txt
     *
     * @return array<int|float> The size of each frame in pixels.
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

    /**
     * ImageMagick stops reading a frame's data once it has all of its pixels,
     * and looks for the next block in what is left of it.
     *
     * @see https://github.com/ImageMagick/ImageMagick/blob/7.1.1-43/coders/gif.c
     *
     * @param bool $legacy Whether to read extensions as releases before 7.1.2-37
     *     do, ImageMagick 6 included: one labelled with a comma starts a frame,
     *     and an application extension with an empty first block goes on after it.
     * @param array<string, int|null> $dataEnds Shared, as both ways of reading mostly meet the same data.
     * @return array<int|float>|null The size of each frame in pixels. Null when the pixel
     *     data is corrupt.
     */
    private static function gifFramesInImageMagick(string $gif, bool $legacy, array &$dataEnds): ?array
    {
        $frames = [];
        $length = strlen($gif);
        $position = 13 + self::colorTableLength($gif, 10);

        while (($position += strcspn($gif, ',!;', $position)) < $length && $gif[$position] !== ';') {
            if ($gif[$position] === '!') {
                $label = substr($gif, $position + 1, 1);
                $next = self::afterSubBlocks($gif, $position + 2);

                if ($legacy && substr($gif, $position + 1, 2) === "\xff\x00") {
                    $next = self::afterSubBlocks($gif, $next);
                }

                $position = $next;

                if (! $legacy || $label !== ',') {
                    continue;
                }

                // The frame follows without a comma of its own.
                $position--;
            }

            if ($position + 10 > $length) {
                break;
            }

            ['width' => $width, 'height' => $height] = unpack('vwidth/vheight', $gif, $position + 5);

            if ($width === 0 || $height === 0) {
                break;
            }

            $frames[] = $width * $height;
            $position += 10 + self::colorTableLength($gif, $position + 9);

            $data = "$position:$width:$height";

            if (! array_key_exists($data, $dataEnds)) {
                $dataEnds[$data] = self::afterGifPixels($gif, $position, $width * $height);
            }

            if (($position = $dataEnds[$data]) === null) {
                return null;
            }
        }

        return $frames;
    }

    /**
     * The position after the last data block that a frame's pixels need. Follows
     * how many pixels each code stands for, without decompressing them.
     *
     * @return int|null Null when the data uses a code before defining it, or codes that are too short.
     */
    private static function afterGifPixels(string $gif, int $position, int|float $pixels): ?int
    {
        $codeSize = ord($gif[$position++] ?? "\0");
        $firstBlock = ord($gif[$position] ?? "\0");

        // Nothing is left over of a single block.
        if ($codeSize > self::MAX_GIF_CODE_BITS || $firstBlock === 0 || ($gif[$position + $firstBlock + 1] ?? "\0") === "\0") {
            return self::afterSubBlocks($gif, $position);
        }

        // Below the format's minimum. Following the shortest codes takes the longest.
        if ($codeSize < 2) {
            return null;
        }

        $clear = 1 << $codeSize;
        $end = $clear + 1;
        $tableSize = 1 << self::MAX_GIF_CODE_BITS;

        // How many pixels each code from $clear on stands for; a lower one is a
        // single pixel. ImageMagick can read the end code as a pixel, and then
        // takes it for a sequence of two.
        $lengths = [0, 2];

        $next = $end + 1;
        $bits = $codeSize + 1;
        $previousLength = null;

        $block = '';
        $offset = 0;
        $buffer = 0;
        $buffered = 0;

        while ($pixels > 0) {
            while ($buffered < $bits) {
                if (! isset($block[$offset])) {
                    $size = ord($gif[$position] ?? "\0");
                    $block = substr($gif, $position + 1, $size);
                    $offset = 0;
                    $position += $size + 1;

                    if ($block === '') {
                        break 2;
                    }
                }

                $buffer |= ord($block[$offset++]) << $buffered;
                $buffered += 8;
            }

            $code = $buffer & ((1 << $bits) - 1);
            $buffer >>= $bits;
            $buffered -= $bits;

            if ($code === $clear) {
                $next = $end + 1;
                $bits = $codeSize + 1;
                $previousLength = null;
            } elseif ($previousLength === null) {
                if ($code > $end) {
                    return null;
                }

                $pixels--;
                $previousLength = $code < $clear ? 1 : 2;
            } elseif ($code === $end) {
                break;
            } else {
                if ($next < $tableSize) {
                    $lengths[$next - $clear] = $previousLength + 1;

                    if (++$next >= 1 << $bits && $bits < self::MAX_GIF_CODE_BITS) {
                        $bits++;
                    }
                }

                if ($code >= $next) {
                    return null;
                }

                $previousLength = $code < $clear ? 1 : $lengths[$code - $clear];
                $pixels -= $previousLength;
            }
        }

        return $position;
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
