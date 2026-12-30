<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Frontend\Compiler;

use Flarum\Frontend\Compiler\Concerns\HasSources;
use Flarum\Frontend\Compiler\Source\DirectorySource;
use Flarum\Frontend\Compiler\Source\SourceCollector;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Filesystem\FilesystemAdapter;
use RuntimeException;

/**
 * Used to copy JS files from a package directory to the assets' directory.
 * Without concatenating them. Primarily used for lazy loading JS modules.
 *
 * @uses HasSources<DirectorySource>
 */
class JsDirectoryCompiler implements CompilerInterface
{
    use HasSources;

    public function __construct(
        protected Cloud $assetsDir,
        protected string $destinationPath,
        protected VersionerInterface $versioner,
    ) {
    }

    public function getFilename(): ?string
    {
        return null;
    }

    public function setFilename(string $filename): void
    {
        //
    }

    public function commit(bool $force = false): void
    {
        /** @var DirectorySource $source */
        foreach ($this->getSources() as $source) {
            $this->compileSource($source, $force);
        }
    }

    public function getUrl(): ?string
    {
        /** @var DirectorySource $source */
        foreach ($this->getSources() as $source) {
            $live = [];
            $this->eachFile($source, function (JsCompiler $compiler) use (&$live): void {
                $compiler->getUrl();
                $live[$compiler->getFilename()] = true;
            });

            $this->pruneStaleRevisions($source, $live);
        }

        return null;
    }

    public function flush(): void
    {
        /** @var DirectorySource $source */
        foreach ($this->getSources() as $source) {
            $this->flushSource($source);
        }

        // Delete the remaining empty directory.
        $this->assetsDir->deleteDirectory($this->destinationPath);
    }

    protected function allowedSourceTypes(): array
    {
        return [DirectorySource::class];
    }

    protected function compileSource(DirectorySource $source, bool $force = false): void
    {
        // Recompile every chunk that currently exists, tracking which ones we
        // wrote so we can tell which manifest entries are now stale.
        $rebuilt = [];
        $this->eachFile($source, function (JsCompiler $compiler) use (&$rebuilt, $force): void {
            $compiler->commit($force);
            $rebuilt[$compiler->getFilename()] = true;
        });

        $this->pruneStaleRevisions($source, $rebuilt);
    }

    /**
     * Delete chunks and maps under their bare names, which only builds before
     * chunks were named after their revision wrote: they hold that build's
     * module ids. Deleted by name, as a bucket may not allow listing.
     *
     * @throws RuntimeException naming the files that could not be deleted
     */
    public function removeUnversionedChunks(): void
    {
        $failed = [];

        /** @var DirectorySource $source */
        foreach ($this->getSources() as $source) {
            $this->eachFile($source, function (JsCompiler $compiler) use (&$failed): void {
                foreach ([$compiler->getFilename(), $compiler->getFilename().'.map'] as $file) {
                    // A disk that does not throw reports a failed delete as false.
                    if (! $this->assetsDir->delete($file)) {
                        $failed[] = $file;
                    }
                }
            });
        }

        if ($failed !== []) {
            throw new RuntimeException('Could not delete '.implode(', ', $failed));
        }
    }

    /**
     * Remove manifest revisions for chunks under this source's destination that
     * no longer exist (an extension was disabled, or a chunk was removed or
     * renamed). The in-place rebuild ({@see \Flarum\Frontend\RecompileFrontendAssets::recompile})
     * deliberately deletes nothing up front, so gone-away chunks must be pruned
     * here, after the surviving set has been (re)established. The revisioned
     * chunk files themselves are left on disk: a client on an older page can
     * still lazy-load the chunk it references instead of hitting a 404.
     *
     * @param array<string, true> $live filenames of the chunks that still exist
     */
    protected function pruneStaleRevisions(DirectorySource $source, array $live): void
    {
        $destinationDir = $this->destinationFor($source);

        foreach ($this->versioner->allRevisions() as $filename => $revision) {
            if (str_starts_with(str_replace('\\', '/', $filename), $destinationDir) && ! isset($live[$filename])) {
                $this->versioner->putRevision($filename, null);
            }
        }
    }

    protected function flushSource(DirectorySource $source): void
    {
        $this->eachFile($source, fn (JsCompiler $compiler) => $compiler->flush());

        $destinationDir = $this->destinationFor($source);

        // Destination can still contain stale chunks.
        $this->assetsDir->deleteDirectory($destinationDir);

        // Delete stale revisions.
        $remainingRevisions = $this->versioner->allRevisions();

        foreach ($remainingRevisions as $filename => $revision) {
            if (str_starts_with(str_replace('\\', '/', $filename), $destinationDir)) {
                $this->versioner->putRevision($filename, null);
            }
        }
    }

    protected function eachFile(DirectorySource $source, callable $callback): void
    {
        $filesystem = $source->getFilesystem();

        foreach ($filesystem->allFiles() as $relativeFilePath) {
            // Source maps ship next to the chunks and are copied along with them.
            // They are never chunks themselves, so don't detect their MIME type.
            if (str_ends_with($relativeFilePath, '.map')) {
                continue;
            }

            // Check both file extension and MIME type to identify JS files.
            // We require at least one of these checks to pass, as MIME type detection
            // can be unreliable for minified/bundled JS files. Only run mime
            // detection (which calls finfo_file and is expensive) when the cheap
            // extension check has already failed.
            $hasJsExtension = str_ends_with($relativeFilePath, '.js');
            $mimeType = $hasJsExtension ? null : $filesystem->mimeType($relativeFilePath);
            $hasJsMimeType = $mimeType === 'application/javascript' || $mimeType === 'text/javascript';

            if (! $hasJsExtension && ! $hasJsMimeType) {
                continue;
            }

            $jsCompiler = $this->compilerFor($source, $filesystem, $relativeFilePath);
            $callback($jsCompiler);
        }
    }

    protected function compilerFor(DirectorySource $source, FilesystemAdapter $filesystem, string $relativeFilePath): JsCompiler
    {
        // Filesystem's root is the actual directory we want to copy.
        // The destination path is relative to the assets' filesystem.

        $jsCompiler = resolve(JsChunkCompiler::class, [
            'assetsDir' => $this->assetsDir,
            // We put each file in `js/extensionId/frontend` (path provided) `/relativeFilePath` (such as `components/LogInModal.js`).
            'filename' => $this->destinationFor($source, $relativeFilePath),
        ]);

        $jsCompiler->addSources(
            fn (SourceCollector $sources): SourceCollector => $sources->addFile($filesystem->path($relativeFilePath), $source->getExtensionId())
        );

        return $jsCompiler;
    }

    protected function destinationFor(DirectorySource $source, ?string $relativeFilePath = null): string
    {
        $extensionId = $source->getExtensionId() ?? 'core';

        return str_replace('\\', '/', str_replace('{ext}', $extensionId, $this->destinationPath).'/'.$relativeFilePath);
    }
}
