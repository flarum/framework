<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Controller;

use Flarum\Api\JsonApi;
use Flarum\Forum\Branding\ImageUpload;
use Flarum\Forum\Branding\ThemeImages;
use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\EncodedImageInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

abstract class UploadImageController extends ShowForumController
{
    protected Filesystem $uploadDir;
    protected string $fileExtension = 'webp';
    protected string $filePathSettingKey = '';
    protected string $filenamePrefix = '';
    protected ?string $validator = null;

    /**
     * The image, as the Theme extender names it, that a theme may set instead.
     */
    protected ?string $themeImage = null;

    public function __construct(
        JsonApi $api,
        protected SettingsRepositoryInterface $settings,
        protected ImageManager $imageManager,
        protected TranslatorInterface $translator,
        Factory $filesystemFactory,
        protected Container $container
    ) {
        parent::__construct($api);

        $this->uploadDir = $filesystemFactory->disk('flarum-assets');
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $filenamePrefix = $this->filenamePrefix($request);

        if ($this->themeImage) {
            $this->container->make(ThemeImages::class)->assertNotSet($this->themeImage, $filenamePrefix);
        }

        $file = Arr::get($request->getUploadedFiles(), $filenamePrefix);

        if (! $file instanceof UploadedFileInterface) {
            throw new ValidationException([
                $filenamePrefix => str_replace(':attribute', $filenamePrefix, $this->translator->trans('validation.required')),
            ]);
        }

        if ($this->validator) {
            $this->container->make($this->validator)->assertImageValid(
                $filenamePrefix,
                $file
            );
        }

        $encodedImage = $this->makeImage($file);

        $upload = new ImageUpload($this->uploadDir, $this->settings);
        $upload->file($this->filePathSettingKey($request, $file), $encodedImage, $filenamePrefix, $this->fileExtension($request, $file));
        $this->prepareUpload($upload, $file, $encodedImage);
        $upload->save();

        $this->afterStore($request, $file);

        return parent::handle(
            // The parent controller expects a show forum request.
            // `GET /api/forum`
            $request->withMethod('GET')->withUri($request->getUri()->withPath('/api/forum'))
        );
    }

    abstract protected function makeImage(UploadedFileInterface $file): EncodedImageInterface|StreamInterface|string;

    protected function prepareUpload(ImageUpload $upload, UploadedFileInterface $file, EncodedImageInterface|StreamInterface|string $image): void
    {
    }

    /**
     * Runs after the image has been stored and its setting saved, before the
     * forum document is returned.
     */
    protected function afterStore(ServerRequestInterface $request, UploadedFileInterface $file): void
    {
    }

    protected function fileExtension(ServerRequestInterface $request, UploadedFileInterface $file): string
    {
        return $this->fileExtension;
    }

    protected function filePathSettingKey(ServerRequestInterface $request, UploadedFileInterface $file): string
    {
        return $this->filePathSettingKey;
    }

    protected function filenamePrefix(ServerRequestInterface $request): string
    {
        return $this->filenamePrefix;
    }
}
