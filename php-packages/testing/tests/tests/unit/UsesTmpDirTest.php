<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Testing\Tests\unit;

use FilesystemIterator;
use Flarum\Testing\integration\UsesTmpDir;
use Illuminate\Cache\FileStore;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class UsesTmpDirTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        // Somewhere that does not exist yet: setupTmpDir() keeps whatever it
        // finds, so only a fresh directory shows what it creates.
        $this->dir = sys_get_temp_dir().'/flarum-testing-'.bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }

            rmdir($this->dir);
        }

        parent::tearDown();
    }

    private function setupTmpDir(): void
    {
        $harness = new class($this->dir) {
            use UsesTmpDir;

            public function __construct(private readonly string $dir)
            {
            }

            public function tmpDir()
            {
                return $this->dir;
            }
        };

        $harness->setupTmpDir();
    }

    #[Test]
    public function the_directory_translations_are_cached_in_is_created()
    {
        $this->setupTmpDir();

        // The translator writes its catalogues here without creating it, so
        // a test that translated anything warned about a missing directory.
        $this->assertDirectoryExists($this->dir.'/storage/locale');
    }

    #[Test]
    public function the_cache_can_be_cleared_before_anything_is_cached()
    {
        $this->setupTmpDir();

        // The store only creates its directory when it first caches something,
        // and reports a missing one as a failed clear.
        $this->assertTrue((new FileStore(new Filesystem, $this->dir.'/storage/cache'))->flush());
    }
}
