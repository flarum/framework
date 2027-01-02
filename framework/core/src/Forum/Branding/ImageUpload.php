<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Branding;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Intervention\Image\Interfaces\EncodedImageInterface;
use League\Flysystem\UnableToWriteFile;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One image and its derivatives. Publish their settings together only after
 * every file has been written under a fresh name.
 *
 * @internal
 */
final class ImageUpload
{
    private array $files = [];
    private array $previous = [];
    private array $values = [];

    public function __construct(
        private readonly Filesystem $disk,
        private readonly SettingsRepositoryInterface $settings
    ) {
    }

    public function file(string $key, EncodedImageInterface|StreamInterface|string|null $contents, string $prefix, string $extension): void
    {
        if ($previous = $this->settings->get($key)) {
            $this->previous[] = $previous;
        }

        if ($contents === null) {
            $this->values[$key] = null;

            return;
        }

        $path = $prefix.'-'.Str::lower(Str::random(8)).'.'.$extension;
        $this->files[$path] = $contents;
        $this->values[$key] = $path;
    }

    /**
     * @param array<string, string> $files file name => contents
     */
    public function fileSet(string $key, array $files): void
    {
        $previous = json_decode((string) $this->settings->get($key), true) ?: [];
        $this->previous = array_merge($this->previous, array_values($previous));
        $suffix = Str::lower(Str::random(8));
        $paths = [];

        foreach ($files as $name => $contents) {
            $path = pathinfo($name, PATHINFO_FILENAME)."-$suffix.".pathinfo($name, PATHINFO_EXTENSION);
            $paths[$name] = $path;
            $this->files[$path] = $contents;
        }

        $this->values[$key] = json_encode($paths);
    }

    public function setting(string $key, string $value): void
    {
        $this->values[$key] = $value;
    }

    public function save(): void
    {
        $attempted = [];

        try {
            foreach ($this->files as $path => $contents) {
                // A write can fail after creating the file, e.g. when setting visibility.
                $attempted[] = $path;

                if (! $this->disk->put($path, $contents, StoredFiles::options($path))) {
                    throw UnableToWriteFile::atLocation($path);
                }
            }

            if (count($this->values) > 1) {
                resolve(ConnectionInterface::class)->transaction($this->saveSettings(...));
            } else {
                $this->saveSettings();
            }
        } catch (Throwable $e) {
            $this->discard($attempted);

            throw $e;
        }

        $this->discard($this->previous);
    }

    private function saveSettings(): void
    {
        foreach ($this->values as $key => $value) {
            $this->settings->set($key, $value);
        }
    }

    private function discard(array $paths): void
    {
        if ($paths === []) {
            return;
        }

        try {
            if ($this->disk->delete($paths)) {
                return;
            }
        } catch (Throwable $e) {
            resolve(LoggerInterface::class)->error($e->getMessage(), ['exception' => $e]);

            return;
        }

        resolve(LoggerInterface::class)->error('Could not delete branding files', ['paths' => $paths]);
    }
}
