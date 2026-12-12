<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Data;

use Flarum\User\AvatarUploader;
use Illuminate\Support\Str;

class Assets extends Type
{
    public static function dataType(): string
    {
        return 'Avatar';
    }

    public function export(): ?array
    {
        $dataExport = [];

        if ($this->user->avatar_url) {
            $fileName = $this->getAvatarFileName();
            $fileType = Str::afterLast($fileName, '.');

            $filesystem = $this->getDisk('flarum-avatars');

            if ($filesystem->exists($fileName)) {
                $file = $filesystem->get($fileName);

                $dataExport[] = ["avatars/avatar-{$this->user->id}.{$fileType}" => $file];
            }
        }

        return $dataExport;
    }

    public static function anonymizeDescription(): string
    {
        return self::deleteDescription();
    }

    public function anonymize(): void
    {
        // Anonymization isn't really possible with avatars, just delete 'em.
        $this->delete();
    }

    public function delete(): void
    {
        if ($this->user->avatar_url) {
            $fileName = $this->getAvatarFileName();

            // Files cannot be rolled back with the database, so only delete
            // them once the erasure transaction has committed. Delegate to
            // AvatarUploader so all HiDPI variants (@2x, @3x) are removed too,
            // not just the base file.
            $this->user->getConnection()->afterCommit(
                fn () => resolve(AvatarUploader::class)->deleteAllVariants($fileName)
            );
        }
    }

    private function getAvatarFileName(): string
    {
        return Str::afterLast($this->user->avatar_url, '/');
    }
}
