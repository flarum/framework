<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\integration\api;

use Flarum\Foundation\Paths;
use Illuminate\Filesystem\Filesystem;

/**
 * For a test of what the Extension Manager reads from the forum's own files:
 * writes them, and takes them away again.
 */
trait WritesForumFiles
{
    /** @var list<string> files and folders to remove after the test */
    protected array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-extension-manager');
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            is_dir($path) ? (new Filesystem)->deleteDirectory($path) : @unlink($path);
        }

        parent::tearDown();
    }

    protected function paths(): Paths
    {
        return $this->app()->getContainer()->make(Paths::class);
    }

    /** @param array<mixed> $contents */
    protected function write(string $path, array $contents): void
    {
        (new Filesystem)->ensureDirectoryExists(dirname($path));
        file_put_contents($path, json_encode($contents));
        $this->written[] = $path;
    }
}
