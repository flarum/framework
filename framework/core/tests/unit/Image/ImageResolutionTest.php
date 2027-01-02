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
use Imagick;
use ImagickException;
use Intervention\Gif\Decoder as GifDecoder;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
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
        // Its bytes are also valid pixel data with codes of 12 bits.
        $hidden = ','.pack('v4', 0, 0, 1, 1)."\x00\x02\x02\x44\x01\x00\x00\x00\x00";

        return [
            'stray bytes between frames' => [2, AnimatedImages::assemble(300, 300, [$frame, "\x00\x07", $frame])],
            'data after the trailer' => [1, AnimatedImages::assemble(300, 300, [$frame]).$frame],
            'no trailer' => [2, substr(AnimatedImages::gif(300, 300, 2), 0, -1)],
            'cut off in the last frame' => [2, substr(AnimatedImages::gif(300, 300, 2), 0, -4)],
            'cut off in the last frame header' => [1, AnimatedImages::assemble(300, 300, [$frame, ",\x00\x00"])],
            'graphic control extension without a terminator' => [2, AnimatedImages::assemble(300, 300, [
                "\x21\xf9\x04\x04\x0a\x00\x00".$nested, $frame,
            ])],
            'frames in the data after the last pixel' => [4, AnimatedImages::assemble(300, 300, [
                substr($frame, 0, -1).chr(3 * strlen($frame)).str_repeat($frame, 3)."\x00",
            ])],
            'frames after a padded pixel data block' => [4, AnimatedImages::assemble(300, 300, [
                substr($frame, 0, -1)."\x01\x00".chr(3 * strlen($frame)).str_repeat($frame, 3)."\x00",
            ])],
            'frames in the same data block as the last pixel' => [1, AnimatedImages::assemble(300, 300, [
                substr($frame, 0, -4).chr(2 + 3 * strlen($frame))."\x44\x01".str_repeat($frame, 3)."\x00",
            ])],
            'extension labelled as a frame' => [3, AnimatedImages::assemble(300, 300, [
                $frame, ...array_fill(0, 2, "\x21,\x00".substr($frame, 9)),
            ])],
            // The frame that other decoders find is in the color table of this one.
            'two frames of different sizes sharing their pixel data' => [4, AnimatedImages::assemble(300, 300, [
                "\x21,\x00".pack('v4', 0, 0, 1, 1)."\x81"."\x00\x00,".pack('v4', 0, 0, 100, 100)."\x00"
                    ."\x0b\x03\x00\x08\x00".chr(3 * strlen($hidden)).str_repeat($hidden, 3)."\x00",
            ])],
            'application extension with an empty first block' => [3, AnimatedImages::assemble(300, 300, [
                $frame, "\x21\xff\x00\x21\xfe\xff".str_pad(str_repeat("\x01", 31)."\x00\x00".$frame.$frame, 255, "\x00")."\x00",
            ])],
            'loop extension with more than a loop count' => [2, AnimatedImages::assemble(300, 300, [
                "\x21\xff\x0bNETSCAPE2.0\x03\x01\x00\x00".$nested, $frame,
            ])],
        ];
    }

    #[Test]
    public function a_gif_with_pixel_data_no_decoder_can_follow_has_no_resolution(): void
    {
        // Code 7 comes up before the frame has that many entries in its table.
        $data = "\x02\x02\xfc\x01\x01\x00\x00";

        $this->assertNull(ImageResolution::of(AnimatedImages::assemble(300, 300, [
            ','.pack('v4', 0, 0, 100, 100)."\x00".$data,
        ])));
    }

    #[Test]
    public function a_gif_with_codes_shorter_than_the_format_allows_has_no_resolution(): void
    {
        foreach ([0, 1] as $codeSize) {
            $this->assertNull(ImageResolution::of(AnimatedImages::assemble(300, 300, [
                ','.pack('v4', 0, 0, 300, 300)."\x00".chr($codeSize)."\x01\xaa\x01\xaa\x00",
            ])));
        }
    }

    #[Test]
    public function pixel_data_over_many_blocks_is_not_mistaken_for_frames(): void
    {
        mt_srand(1);

        foreach ([2, 16, 256] as $colors) {
            $image = imagecreate(300, 200);

            for ($i = 0; $i < $colors; $i++) {
                imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            }

            for ($i = 0; $i < 300 * 200; $i++) {
                imagesetpixel($image, $i % 300, intdiv($i, 300), mt_rand(0, $colors - 1));
            }

            foreach ([false, true] as $interlace) {
                imageinterlace($image, $interlace);
                ob_start();
                imagegif($image);

                $this->assertResolution(1, 300 * 200, ob_get_clean());
            }
        }
    }

    /**
     * getimagesize() takes the two bytes after any marker for a length, also
     * after the ones that have none.
     */
    #[Test]
    #[DataProvider('markersWithoutLength')]
    public function a_jpeg_counts_as_the_size_a_decoder_reads(string $marker): void
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(400, 300));
        $jpeg = ob_get_clean();

        $decoy = "\xff\xc0\x00\x11\x08".pack('n2', 10, 10)."\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01";
        $jpeg = "\xff\xd8\xff$marker\x00\x06\xff\xfe".pack('n', strlen($decoy) + 2).$decoy.substr($jpeg, 2);

        $this->assertSame([10, 10], array_slice(getimagesizefromstring($jpeg), 0, 2));
        $this->assertSame(400, imagesx(imagecreatefromstring($jpeg)));
        $this->assertResolution(1, 400 * 300, $jpeg);
    }

    public static function markersWithoutLength(): array
    {
        return ['TEM' => ["\x01"], 'RST0' => ["\xd0"]];
    }

    /**
     * libjpeg reads up to ten components.
     */
    #[Test]
    #[DataProvider('componentCounts')]
    public function a_jpeg_header_counts_whatever_its_number_of_components(int $components): void
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(10, 10));

        $this->assertResolution(1, 400 * 300, ob_get_clean()."\xff\xc2".pack('nCn2C', 8 + 3 * $components, 8, 300, 400, $components));
    }

    public static function componentCounts(): array
    {
        return array_map(fn (int $components): array => [$components], range(1, 10));
    }

    #[Test]
    public function a_png_that_does_not_start_with_its_header_has_no_resolution(): void
    {
        $png = file_get_contents(self::FIXTURES.'avatar.png');
        $data = 'prVt'.pack('N2', 10, 10)."\x08\x02\x00\x00\x00";

        $this->assertNull(ImageResolution::of(substr_replace($png, pack('N', 13).$data.pack('N', crc32($data)), 8, 0)));
    }

    #[Test]
    #[DataProvider('pngCanvases')]
    public function a_png_counts_as_its_canvas_in_imagemagick(int $expected, string $type, string $data): void
    {
        $chunk = self::pngChunk($type, $data);

        $this->assertResolution(1, $expected, substr_replace(self::png(200, 100), $chunk, 33, 0));
        $this->assertResolution(1, $expected, substr_replace(self::png(200, 100), $chunk, -12, 0));
    }

    #[Test]
    #[RequiresPhpExtension('imagick')]
    #[DataProvider('pngCanvases')]
    public function imagemagick_draws_a_png_on_the_canvas_it_counts_as(int $expected, string $type, string $data): void
    {
        $image = ImageManager::imagick()->read(substr_replace(self::png(200, 100), self::pngChunk($type, $data), 33, 0));

        $this->assertLessThanOrEqual($expected, $image->width() * $image->height());
    }

    public static function pngCanvases(): array
    {
        return [
            'caNv' => [400 * 300, 'caNv', pack('N4', 400, 300, 0, 0)],
            'caNv without a height' => [400 * 100, 'caNv', pack('N4', 400, 0, 0, 0)],
            'caNv narrower but higher than the image' => [100 * 300, 'caNv', pack('N4', 100, 300, 0, 0)],
            'caNv smaller than the image' => [200 * 100, 'caNv', pack('N4', 20, 10, 0, 0)],
            'caNv with only an offset' => [200 * 100, 'caNv', pack('N4', 0, 0, 5000, 5000)],
            'vpAg' => [400 * 300, 'vpAg', pack('N2', 400, 300)."\x00"],
            'vpAg in another unit than pixels' => [200 * 100, 'vpAg', pack('N2', 400, 300)."\x01"],
            'oFFs' => [200 * 100, 'oFFs', pack('N2', 5000, 5000)."\x00"],
        ];
    }

    private static function png(int $width, int $height): string
    {
        ob_start();
        imagepng(imagecreatetruecolor($width, $height));

        return ob_get_clean();
    }

    private static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    /**
     * ImageMagick can go by a signature further on, and pick another decoder
     * than the start of the file calls for.
     */
    #[Test]
    #[DataProvider('laterSignatures')]
    public function a_file_with_the_signature_of_another_format_has_no_resolution(int $offset, string $signature): void
    {
        $gif = AnimatedImages::assemble(300, 300, [AnimatedImages::frame()]).str_repeat("\x00", 3000);

        $this->assertResolution(1, 300 * 300, $gif);
        $this->assertNull(ImageResolution::of(substr_replace($gif, $signature, $offset, strlen($signature))));
    }

    public static function laterSignatures(): array
    {
        return [
            'CALS' => [8, 'rorient:'],
            'CALS with a version' => [21, 'version: MIL-STD-1840'],
            'EMF' => [40, " EMF\x00\x00\x01\x00"],
            'PDB' => [60, 'vIMGView'],
            'DICOM' => [128, 'DICM'],
            'PICT' => [522, "\x00\x11\x02\xff\x0c\x00"],
            'Photo CD' => [2048, 'PCD_'],
        ];
    }

    #[Test]
    public function a_gif_of_an_unknown_version_has_no_resolution(): void
    {
        $this->assertNull(ImageResolution::of('GIF00a'.substr(AnimatedImages::gif(300, 300, 1), 6)));
    }

    #[Test]
    public function every_bitmap_in_a_file_is_counted(): void
    {
        $this->assertResolution(1, 300 * 300, AnimatedImages::bitmaps([[300, 300]]));
        $this->assertResolution(3, 300 * 300 + 400 * 500 + 300 * 300, AnimatedImages::bitmaps([[300, 300], [400, 500], [10, 10]]));
    }

    #[Test]
    #[DataProvider('embeddedFormats')]
    public function a_bitmap_that_embeds_another_format_has_no_resolution(int $compression): void
    {
        $this->assertNull(ImageResolution::of(substr_replace(AnimatedImages::bitmaps([[10, 10]]), pack('V', $compression), 30, 4)));
    }

    public static function embeddedFormats(): array
    {
        return ['jpeg' => [4], 'png' => [5]];
    }

    #[Test]
    #[RequiresPhpExtension('imagick')]
    #[DataProvider('bitmapSignatures')]
    public function it_counts_the_bitmaps_imagemagick_finds(string $signature): void
    {
        $bitmaps = AnimatedImages::bitmaps([[300, 300], [400, 500], [10, 10]]);
        $bitmaps = 'BM'.str_replace('BM', $signature, substr($bitmaps, 2));

        $imagick = new Imagick();
        $imagick->readImageBlob($bitmaps);

        $resolution = ImageResolution::of($bitmaps);
        $pixels = 0;

        foreach ($imagick->coalesceImages() as $frame) {
            $pixels += $frame->getImageWidth() * $frame->getImageHeight();
        }

        $this->assertSame(3, $imagick->getNumberImages());
        $this->assertSame(3, $resolution->frames);
        $this->assertGreaterThanOrEqual($pixels, $resolution->pixels);
    }

    public static function bitmapSignatures(): array
    {
        return [['BM'], ['bm'], ['bM'], ['CI'], ['ci']];
    }

    #[Test]
    #[RequiresPhpExtension('imagick')]
    public function it_counts_the_frames_imagemagick_finds(): void
    {
        mt_srand(1);

        $frame = AnimatedImages::frame();
        $descriptor = ','.pack('v4', 0, 0, 2, 1)."\x00\x02";
        $blocks = [
            $frame,
            // Two pixels: in one data block, over two, and with blocks to spare.
            $descriptor."\x02\x04\x0a\x00",
            $descriptor."\x01\x04\x01\x0a\x00",
            $descriptor."\x02\x04\x0a".chr(strlen($frame)).$frame."\x00",
            $descriptor."\x02\x04\x0a\x02,!\x00",
            "\x21,\x00",
            "\x21,\x02,,\x00",
            "\x21\xff\x00",
            "\x21\xff\x0bNETSCAPE2.0\x03\x01\x00\x00\x00",
            "\x21\xfe".chr(strlen($frame) + 1)."\x00".$frame."\x00",
            "\x00\x07",
        ];
        $compared = 0;

        for ($i = 0; $i < 2000; $i++) {
            $gif = AnimatedImages::assemble(300, 300, array_map(
                fn (): string => $blocks[mt_rand(0, count($blocks) - 1)],
                range(1, mt_rand(1, 8))
            ));

            try {
                $imagick = new Imagick();
                $imagick->readImageBlob($gif);
            } catch (ImagickException) {
                continue;
            }

            $this->assertGreaterThanOrEqual($imagick->getNumberImages(), ImageResolution::of($gif)->frames, bin2hex($gif));
            $compared++;
        }

        $this->assertGreaterThan(200, $compared);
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
                fn (): string => $blocks[mt_rand(0, count($blocks) - 1)],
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
