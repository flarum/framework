<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Image;

use Flarum\Image\ImageResolution;
use Flarum\Testing\unit\TestCase;
use Flarum\Tests\fixtures\AnimatedImages;
use Intervention\Gif\Decoder as GifDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__.'/../../fixtures/AnimatedImages.php';

class ImageResolutionTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../fixtures/assets/';

    private function assertResolution(int $frames, int $pixels, string $contents): void
    {
        $resolution = ImageResolution::of($contents);

        $this->assertNotNull($resolution);
        $this->assertSame([$frames, $pixels], [$resolution->frames, $resolution->pixels]);
    }

    #[Test]
    public function a_file_that_is_not_an_image_has_no_resolution(): void
    {
        $this->assertNull(ImageResolution::of('not an image'));
        $this->assertNull(ImageResolution::of(''));
        $this->assertNull(ImageResolution::of('GIF89a'));
    }

    #[Test]
    public function a_gif_with_an_empty_canvas_has_no_resolution(): void
    {
        $this->assertNull(ImageResolution::of(AnimatedImages::gif(0, 300, 2)));
        $this->assertNull(ImageResolution::of(AnimatedImages::gif(300, 0, 2)));
    }

    #[Test]
    public function dimensions_beyond_the_integer_range_are_counted(): void
    {
        $header = 'IHDR'.pack('N2', 0xFFFFFFFF, 0xFFFFFFFF)."\x08\x02\x00\x00\x00";
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).$header.pack('N', crc32($header));

        $this->assertGreaterThan(PHP_INT_MAX / 2, ImageResolution::of($png)->pixels);
    }

    #[Test]
    public function webp_frames_are_counted_up_to_the_end_of_the_container(): void
    {
        $contents = file_get_contents(self::FIXTURES.'animated.webp');
        $frames = substr_count($contents, 'ANMF');
        $first = strpos($contents, 'ANMF');

        $this->assertSame($frames, ImageResolution::of($contents.substr($contents, $first))->frames);

        // A first frame that declares the rest of the file as its own.
        $contents = substr_replace($contents, pack('V', strlen($contents) - $first - 8), $first + 4, 4);

        $this->assertSame($frames, ImageResolution::of($contents)->frames);
    }

    #[Test]
    #[DataProvider('stillImages')]
    public function a_still_image_counts_its_pixels_once(string $file): void
    {
        $contents = file_get_contents(self::FIXTURES.$file);
        [$width, $height] = getimagesizefromstring($contents);

        $this->assertResolution(1, $width * $height, $contents);
    }

    public static function stillImages(): array
    {
        return [['avatar.png'], ['avatar.jpg'], ['avatar.gif']];
    }

    #[Test]
    public function every_frame_of_a_gif_counts_as_the_whole_canvas(): void
    {
        $this->assertResolution(5, 5 * 400 * 300, AnimatedImages::gif(400, 300, 5));
    }

    #[Test]
    public function every_frame_of_a_webp_counts_as_the_whole_canvas(): void
    {
        $contents = file_get_contents(self::FIXTURES.'animated.webp');
        $frames = substr_count($contents, 'ANMF');

        $this->assertGreaterThan(1, $frames);

        // Declare a 500x400 canvas.
        $contents = substr_replace($contents, "\xf3\x01\x00\x8f\x01\x00", 24, 6);

        $this->assertResolution($frames, $frames * 500 * 400, $contents);
    }

    #[Test]
    public function a_small_frame_of_an_animation_counts_as_the_minimum(): void
    {
        $this->assertResolution(3, 3 * ImageResolution::MIN_FRAME_PIXELS, AnimatedImages::gif(16, 16, 3));
    }

    #[Test]
    public function a_gif_frame_larger_than_its_canvas_counts_in_full(): void
    {
        $this->assertResolution(1, 600 * 500, AnimatedImages::gif(10, 10, 1, 600, 500));
    }

    #[Test]
    public function comments_and_color_tables_are_not_mistaken_for_frames(): void
    {
        $descriptor = ','.pack('v4', 0, 0, 1, 1)."\x00";

        $this->assertResolution(2, 2 * 300 * 300, AnimatedImages::assemble(300, 300, [
            "\x21\xfe".chr(strlen($descriptor)).$descriptor."\x00",
            AnimatedImages::frame(),
            // A frame with its own color table of two entries.
            ','.pack('v4', 0, 0, 1, 1)."\x80".',,,,,,'."\x02\x02\x4c\x01\x00",
        ]));
    }

    #[Test]
    #[DataProvider('irregularGifs')]
    public function an_irregular_gif_counts_every_frame_a_decoder_may_read(int $expected, string $contents): void
    {
        $this->assertSame($expected, ImageResolution::of($contents)?->frames);
    }

    public static function irregularGifs(): array
    {
        $frame = AnimatedImages::frame();
        $nested = chr(strlen($frame)).$frame."\x00";

        return [
            'stray bytes between frames' => [2, AnimatedImages::assemble(300, 300, [$frame, "\x00\x07", $frame])],
            'data after the trailer' => [1, AnimatedImages::assemble(300, 300, [$frame]).$frame],
            'no trailer' => [2, substr(AnimatedImages::gif(300, 300, 2), 0, -1)],
            'cut off in the last frame' => [2, substr(AnimatedImages::gif(300, 300, 2), 0, -4)],
            'cut off in the last frame header' => [1, AnimatedImages::assemble(300, 300, [$frame, ",\x00\x00"])],
            'graphic control extension without a terminator' => [2, AnimatedImages::assemble(300, 300, [
                "\x21\xf9\x04\x04\x0a\x00\x00".$nested, $frame,
            ])],
            'loop extension with more than a loop count' => [2, AnimatedImages::assemble(300, 300, [
                "\x21\xff\x0bNETSCAPE2.0\x03\x01\x00\x00".$nested, $frame,
            ])],
        ];
    }

    #[Test]
    public function it_counts_the_frames_the_gif_decoder_finds(): void
    {
        mt_srand(1);

        $blocks = [
            AnimatedImages::frame(),
            "\x21\xf9\x04\x04\x0a\x00\x00\x00",
            "\x21\xf9\x04\x04\x0a\x00\x00\x03",
            "\x21\xff\x0bNETSCAPE2.0\x03\x01\x00\x00\x00",
            "\x21\xff\x0bXMP DataXMP\x02,,\x00",
            "\x21\xfe\x03,;!\x00",
            "\x21\x01\x0c".str_repeat("\x00", 12)."\x02hi\x00",
        ];
        $compared = 0;

        for ($i = 0; $i < 2000; $i++) {
            $gif = AnimatedImages::assemble(300, 300, array_map(
                fn () => $blocks[mt_rand(0, count($blocks) - 1)],
                range(1, mt_rand(1, 8))
            ));

            try {
                $frames = count(GifDecoder::decode($gif)->getFrames());
            } catch (\Throwable) {
                continue;
            }

            $this->assertGreaterThanOrEqual($frames, ImageResolution::of($gif)->frames, bin2hex($gif));
            $compared++;
        }

        $this->assertGreaterThan(200, $compared);
    }
}
