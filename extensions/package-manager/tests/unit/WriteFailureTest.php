<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Config\JsonFile;
use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\WorkDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A file that cannot be written is something the admin can put right, so it
 * reaches them as a refusal naming the file, not as "something went wrong".
 */
class WriteFailureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-write-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_a_folder_that_cannot_be_written_to(): void
    {
        $path = $this->dir.'/missing/composer.json';

        $this->assertRefused($path, fn () => (new JsonFile(EnglishTranslator::make(), $path))->write(['name' => 'a/b']));
    }

    public function test_a_file_that_cannot_be_replaced(): void
    {
        $path = $this->dir.'/composer.json';
        mkdir($path);

        $this->assertRefused($path, fn () => (new JsonFile(EnglishTranslator::make(), $path))->write(['name' => 'a/b']));
        $this->assertSame([$path], glob($this->dir.'/*'), 'the temporary file is removed');
    }

    #[DataProvider('writes')]
    public function test_a_disk_that_fills_up_leaves_the_file_and_its_backup_as_they_were(int $full): void
    {
        $path = $this->dir.'/composer.json';
        file_put_contents($path, '{"name":"a/b"}');
        file_put_contents($path.'.extension-manager-backup', '{"name":"before"}');

        $file = new class(EnglishTranslator::make(), $path) extends JsonFile {
            public int $full = 0;
            private int $created = 0;

            protected function create(string $path, int $mode)
            {
                if (++$this->created !== $this->full) {
                    return parent::create($path, $mode);
                }

                touch($path);

                return fopen('fullsoon://x', 'w');
            }
        };
        $file->full = $full;

        stream_wrapper_register('fullsoon', FillsUpAfterFiveBytes::class);

        try {
            $this->assertRefused($path, fn () => $file->write(['name' => 'c/d']));
        } finally {
            stream_wrapper_unregister('fullsoon');
        }

        $this->assertSame('{"name":"a/b"}', file_get_contents($path));
        $this->assertSame('{"name":"before"}', file_get_contents($path.'.extension-manager-backup'));
        $this->assertSame([$path, $path.'.extension-manager-backup'], glob($this->dir.'/*'), 'the temporary files are removed');
    }

    public static function writes(): array
    {
        return ['the new file' => [1], 'the backup' => [2]];
    }

    public function test_a_file_that_cannot_be_read(): void
    {
        $path = $this->dir.'/composer.json';
        file_put_contents($path, '{}');
        chmod($path, 0);

        if (is_readable($path)) {
            $this->markTestSkipped('Running as root, who can read everything.');
        }

        try {
            (new JsonFile(EnglishTranslator::make(), $path))->read();
            $this->fail('The read should have been refused.');
        } catch (RefusedException $e) {
            $this->assertSame('file_unreadable', $e->getType());
            $this->assertStringContainsString($path, $e->getMessage());
        }
    }

    public function test_the_run_folder_cannot_be_made(): void
    {
        touch($this->dir.'/file');
        $runs = $this->dir.'/file/runs';

        $this->assertRefused($runs, fn () => (new RunStore(EnglishTranslator::make(), $runs))->save(Run::start('r1', 1)));
    }

    public function test_a_run_record_cannot_be_replaced(): void
    {
        mkdir($this->dir.'/r1.json');

        $this->assertRefused($this->dir.'/r1.json', fn () => (new RunStore(EnglishTranslator::make(), $this->dir))->save(Run::start('r1', 1)));
    }

    public function test_a_runs_own_folder_cannot_be_made(): void
    {
        touch($this->dir.'/file');

        $this->assertRefused($this->dir.'/file', fn (): WorkDir => (new WorkDir(EnglishTranslator::make(), $this->dir.'/file', 'r1'))->create());
    }

    /** A run that starts without its list of packages would update every package instead. */
    public function test_what_was_asked_for_cannot_be_recorded(): void
    {
        $work = (new WorkDir(EnglishTranslator::make(), $this->dir, 'r1'))->create();
        mkdir($work->root().'/requested.json');

        $this->assertRefused($work->root().'/requested.json', fn () => $work->remember(['a/b']));
    }

    private function assertRefused(string $path, \Closure $write): void
    {
        try {
            $write();
        } catch (RefusedException $e) {
            $this->assertSame('file_unwritable', $e->getType());
            $this->assertSame(500, $e->getStatus());
            $this->assertStringContainsString($path, $e->getMessage());

            return;
        }

        $this->fail('The write should have been refused.');
    }
}

/** A stream that takes the first few bytes and then no more, as a file does on a disk that has just filled up. */
class FillsUpAfterFiveBytes
{
    /** @var resource|null */
    public $context;

    private int $room = 5;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $taken = min($this->room, strlen($data));
        $this->room -= $taken;

        return $taken;
    }
}
