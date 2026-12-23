<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Controller;

use Flarum\Admin\LogoValidator;
use Flarum\Forum\Branding\ImageUpload;
use Flarum\Mail\EmailLogo;
use Intervention\Image\Interfaces\EncodedImageInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

class UploadLogoController extends UploadImageController
{
    protected string $filePathSettingKey = 'logo_path';
    protected string $filenamePrefix = 'logo';
    private string $resolvedExtension = 'webp';
    protected ?string $validator = LogoValidator::class;
    protected ?string $themeImage = 'logo';

    /**
     * Whether to also store an email-safe copy of the logo, which emails fall
     * back to when no email logo has been uploaded.
     */
    protected bool $makeEmailCopy = true;

    protected function makeImage(UploadedFileInterface $file): EncodedImageInterface
    {
        $logo = $this->container->make('flarum.forum.logo');

        $image = $this->imageManager->read($file->getStream()->getMetadata('uri'))
            ->scale(height: $logo['height']);

        if ($image->isAnimated()) {
            $this->resolvedExtension = 'gif';

            return $image->toGif();
        }

        $this->resolvedExtension = 'webp';

        return $image->toWebp(quality: $logo['quality']);
    }

    protected function prepareUpload(ImageUpload $upload, UploadedFileInterface $file, EncodedImageInterface|StreamInterface|string $image): void
    {
        if ($this->makeEmailCopy) {
            $this->container->make(EmailLogo::class)->prepareCopy($upload, $file->getStream()->getMetadata('uri'));
        }
    }

    protected function fileExtension(ServerRequestInterface $request, UploadedFileInterface $file): string
    {
        return $this->resolvedExtension;
    }
}
