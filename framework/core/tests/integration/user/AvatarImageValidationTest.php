<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\user;

use Error;
use Flarum\Foundation\ValidationException;
use Flarum\Testing\integration\TestCase;
use Flarum\Tests\fixtures\AnimatedImages;
use Flarum\User\AvatarValidator;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ColorInterface;
use Intervention\Image\Interfaces\DriverInterface;
use Intervention\Image\Interfaces\ImageInterface;
use Laminas\Diactoros\UploadedFile;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__.'/../../fixtures/AnimatedImages.php';

class AvatarImageValidationTest extends TestCase
{
    private function validator(string|DriverInterface|null $driver = null): AvatarValidator
    {
        $parameters = $driver ? ['imageManager' => new ImageManager($driver)] : [];

        return $this->app()->getContainer()->make(AvatarValidator::class, $parameters);
    }

    private function uploadedFile(string $path, string $mediaType, string $filename): UploadedFile
    {
        return new UploadedFile($path, filesize($path) ?: 0, UPLOAD_ERR_OK, $filename, $mediaType);
    }

    #[Test]
    public function accepts_a_normal_image(): void
    {
        $file = $this->uploadedFile(__DIR__.'/../../fixtures/assets/avatar.png', 'image/png', 'avatar.png');

        $this->validator()->assertImageValid('avatar', $file);

        // No exception thrown means the image validated successfully.
        $this->addToAssertionCount(1);
    }

    /**
     * A tiny PNG that declares enormous dimensions in its header ("decompression
     * bomb") must be rejected *before* it is decoded, so it can never force a
     * huge memory allocation.
     *
     * @see https://cwe.mitre.org/data/definitions/409.html
     */
    #[Test]
    public function rejects_a_decompression_bomb(): void
    {
        // 33-byte PNG declaring 30000x30000 (900 megapixels). getimagesize reads
        // the dimensions from the IHDR header without allocating the pixel buffer.
        $ihdr = 'IHDR'.pack('N', 30000).pack('N', 30000)."\x08\x02\x00\x00\x00";
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));

        $path = tempnam(sys_get_temp_dir(), 'bomb').'.png';
        file_put_contents($path, $png);

        try {
            $file = $this->uploadedFile($path, 'image/png', 'bomb.png');

            $this->expectException(ValidationException::class);

            $this->validator()->assertImageValid('avatar', $file);
        } finally {
            @unlink($path);
        }
    }

    private function temporaryFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'image');
        file_put_contents($path, $contents);

        return $path;
    }

    #[Test]
    public function accepts_an_animated_gif_within_the_maximum_resolution(): void
    {
        $path = $this->temporaryFile(AnimatedImages::gif(1000, 1000, 24));

        try {
            $this->validator(GdDriver::class)->assertImageValid('avatar', $this->uploadedFile($path, 'image/gif', 'avatar.gif'));
            $this->addToAssertionCount(1);
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function counts_every_frame_of_an_animated_gif_towards_the_maximum_resolution(): void
    {
        $path = $this->temporaryFile(AnimatedImages::gif(1000, 1000, 25));
        $driver = new class extends GdDriver {
            public function handleInput(mixed $input, array $decoders = []): ImageInterface|ColorInterface
            {
                throw new LogicException('The image must be rejected before it is decoded.');
            }
        };

        try {
            $this->validator($driver)->assertImageValid('avatar', $this->uploadedFile($path, 'image/gif', 'avatar.gif'));
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame(
                ['avatar' => 'The animation is too large. Use smaller dimensions or fewer frames.'],
                $e->getAttributes()
            );
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function gd_still_says_why_it_rejects_an_animated_webp_over_the_maximum_resolution(): void
    {
        // Declare a 4000x4000 canvas.
        $path = $this->temporaryFile(substr_replace(
            file_get_contents(__DIR__.'/../../fixtures/assets/animated.webp'),
            "\x9f\x0f\x00\x9f\x0f\x00",
            24,
            6
        ));

        try {
            $this->validator(GdDriver::class)->assertImageValid('avatar', $this->uploadedFile($path, 'image/webp', 'animated.webp'));
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame(
                ['avatar' => "Animated WebP images aren't supported. Use a GIF or a still image instead."],
                $e->getAttributes()
            );
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function gd_rejects_an_animated_webp_with_a_specific_message(): void
    {
        $file = $this->uploadedFile(__DIR__.'/../../fixtures/assets/animated.webp', 'image/webp', 'animated.webp');

        try {
            $this->validator(GdDriver::class)->assertImageValid('avatar', $file);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame(
                ['avatar' => "Animated WebP images aren't supported. Use a GIF or a still image instead."],
                $e->getAttributes()
            );
        }
    }

    #[Test]
    #[RequiresPhpExtension('imagick')]
    public function imagick_accepts_an_animated_webp(): void
    {
        if (! in_array('WEBP', \Imagick::queryFormats('WEBP'), true)) {
            $this->markTestSkipped('ImageMagick was built without WebP support.');
        }

        $file = $this->uploadedFile(__DIR__.'/../../fixtures/assets/animated.webp', 'image/webp', 'animated.webp');

        $this->validator(ImagickDriver::class)->assertImageValid('avatar', $file);

        $this->addToAssertionCount(1);
    }

    public static function gifsGdCannotDecode(): array
    {
        return [
            'reserved disposal method' => ['reserved-disposal-method.gif'],
            'animation without graphic control extensions' => ['no-graphic-control-extension.gif'],
        ];
    }

    #[Test]
    #[DataProvider('gifsGdCannotDecode')]
    public function gd_rejects_a_gif_its_decoder_fails_on(string $name): void
    {
        $file = $this->uploadedFile(__DIR__.'/../../fixtures/assets/'.$name, 'image/gif', $name);

        try {
            $this->validator(GdDriver::class)->assertImageValid('avatar', $file);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame(['avatar' => 'The avatar field must be an image.'], $e->getAttributes());
        }
    }

    #[Test]
    #[RequiresPhpExtension('imagick')]
    #[DataProvider('gifsGdCannotDecode')]
    public function imagick_accepts_a_gif_the_gd_decoder_fails_on(string $name): void
    {
        $file = $this->uploadedFile(__DIR__.'/../../fixtures/assets/'.$name, 'image/gif', $name);

        $this->validator(ImagickDriver::class)->assertImageValid('avatar', $file);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function a_php_error_on_another_format_is_not_reported_as_an_invalid_image(): void
    {
        $driver = new class extends GdDriver {
            public function handleInput(mixed $input, array $decoders = []): ImageInterface|ColorInterface
            {
                throw new Error('Call to undefined function imagecreatefrompng()');
            }
        };
        $file = $this->uploadedFile(__DIR__.'/../../fixtures/assets/avatar.png', 'image/png', 'avatar.png');

        $this->expectException(Error::class);
        $this->expectExceptionMessage('imagecreatefrompng');

        $this->app()->getContainer()
            ->make(AvatarValidator::class, ['imageManager' => new ImageManager($driver)])
            ->assertImageValid('avatar', $file);
    }

    #[Test]
    #[RequiresPhpExtension('imagick')]
    public function a_php_error_on_a_gif_from_another_driver_is_not_reported_as_an_invalid_image(): void
    {
        $driver = new class extends ImagickDriver {
            public function handleInput(mixed $input, array $decoders = []): ImageInterface|ColorInterface
            {
                throw new Error('Imagick is broken');
            }
        };
        $file = $this->uploadedFile(__DIR__.'/../../fixtures/assets/avatar.gif', 'image/gif', 'avatar.gif');

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Imagick is broken');

        $this->app()->getContainer()
            ->make(AvatarValidator::class, ['imageManager' => new ImageManager($driver)])
            ->assertImageValid('avatar', $file);
    }

    #[Test]
    public function an_undecodable_webp_that_is_not_animated_keeps_the_generic_message(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'webp');
        // A valid VP8X header (16x16, no animation flag) with no image data.
        file_put_contents($path, 'RIFF'.pack('V', 22).'WEBPVP8X'.pack('V', 10)."\x00\x00\x00\x00\x0f\x00\x00\x0f\x00\x00");

        try {
            $this->validator(GdDriver::class)->assertImageValid('avatar', $this->uploadedFile($path, 'image/webp', 'still.webp'));
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame(['avatar' => 'The avatar field must be an image.'], $e->getAttributes());
        } finally {
            @unlink($path);
        }
    }
}
