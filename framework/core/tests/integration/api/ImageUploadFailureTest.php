<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api;

use Flarum\Testing\integration\TestCase;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class ImageUploadFailureTest extends TestCase
{
    public static function failures(): array
    {
        return [
            'logo' => ['logo', 1, ['logo_path', 'logo_email_copy_path', 'logo_email_copy_size']],
            'email copy' => ['logo', 2, ['logo_path', 'logo_email_copy_path', 'logo_email_copy_size']],
            'favicon ICO' => ['favicon', 2, ['favicon_path', 'favicon_ico_path']],
            'partial icon set' => ['app-icon', 4, ['app_icon_path', 'app_icon_paths']],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_failed_write_preserves_the_previous_upload(string $field, int $failAt, array $keys): void
    {
        $manager = $this->app()->getContainer()->make('filesystem');
        $assets = $manager->disk('flarum-assets');
        $disk = m::mock($assets);
        $settings = fn () => $this->database()->table('settings')->whereIn('key', $keys)->orderBy('key')->pluck('value', 'key')->all();
        $during = null;
        $remaining = null;
        $disk->shouldReceive('put')->andReturnUsing(function (...$args) use ($assets, &$remaining, $settings, &$during) {
            if ($remaining !== null && --$remaining === 0) {
                $during = $settings();
                $assets->put(...$args);

                return false;
            }

            return $assets->put(...$args);
        });
        $manager->set('flarum-assets', $disk);

        $path = tempnam(sys_get_temp_dir(), 'flarum-upload-');
        imagepng(imagecreatetruecolor(512, 512), $path);
        $upload = fn (): ResponseInterface => $this->send(
            $this->request('POST', '/api/'.$field, ['authenticatedAs' => 1])
                ->withUploadedFiles([$field => new UploadedFile(new Stream($path), filesize($path), UPLOAD_ERR_OK, 'image.png', 'image/png')])
        );

        try {
            $this->assertSame(200, $upload()->getStatusCode());
            $before = $settings();
            $this->assertCount(count($keys), $before);
            $files = $assets->files();

            $remaining = $failAt;
            $response = $upload();

            $this->assertSame(500, $response->getStatusCode());
            $this->assertSame($before, $settings());
            $this->assertSame($before, $during);
            $this->assertEqualsCanonicalizing($files, $assets->files());
        } finally {
            unlink($path);
        }
    }
}
