<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\Status;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use PHPUnit\Framework\TestCase;

/**
 * What a person or script checks before touching vendor/: a `composer install`
 * run by hand mid-update overwrote the autoloader under it (2026-12-02).
 */
final class StatusTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir().'/mw-status-'.bin2hex(random_bytes(4));
        mkdir($this->storage.'/extension-manager/locks', 0775, true);
        mkdir($this->storage.'/vendor', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->storage));
    }

    public function test_idle_when_no_update_is_running(): void
    {
        $this->assertSame(Status::IDLE, Status::of($this->storage, $this->storage.'/vendor')['code']);
    }

    public function test_a_running_update_is_running_until_it_finishes(): void
    {
        $store = new RunStore(EnglishTranslator::make(), $this->storage.'/extension-manager/runs');
        $run = Run::start('r1', time());
        $store->save($run);

        $status = Status::of($this->storage, $this->storage.'/vendor');
        $this->assertSame(Status::RUNNING, $status['code']);
        $this->assertStringContainsString('Update r1 is running', $status['lines'][0]);

        $store->save($run->finished(time(), 'Finished'));
        $this->assertSame(Status::IDLE, Status::of($this->storage, $this->storage.'/vendor')['code']);
    }

    /** A run saved by an older version has no runs/live: the record itself still counts. */
    public function test_a_running_record_without_the_live_pointer_is_still_running(): void
    {
        $store = new RunStore(EnglishTranslator::make(), $this->storage.'/extension-manager/runs');
        $store->save(Run::start('r1', time()));
        unlink($this->storage.'/extension-manager/runs/live');

        $this->assertSame(Status::RUNNING, Status::of($this->storage, $this->storage.'/vendor')['code']);
    }

    public function test_it_says_when_a_step_holds_the_lock(): void
    {
        (new RunStore(EnglishTranslator::make(), $this->storage.'/extension-manager/runs'))->save(Run::start('r1', time()));
        $lock = fopen($this->storage.'/extension-manager/locks/r1.lock', 'c');
        flock($lock, LOCK_EX);

        // Another process asks: flock locks are per open file description.
        $autoload = is_file(dirname(__DIR__, 2).'/vendor/autoload.php') ? dirname(__DIR__, 2).'/vendor/autoload.php' : dirname(__DIR__, 4).'/vendor/autoload.php';
        exec('php -r '.escapeshellarg('require "'.$autoload.'"; echo implode("\n", Flarum\ExtensionManager\Run\Status::of("'.$this->storage.'", "'.$this->storage.'/vendor")["lines"]);'), $out);

        $this->assertStringContainsString('a step is working on it right now', implode("\n", $out));
        fclose($lock);
    }

    public function test_a_swap_nothing_is_working_on_says_to_load_a_page_not_to_run_composer(): void
    {
        (new RunStore(EnglishTranslator::make(), $this->storage.'/extension-manager/runs'))->save(Run::start('r1', time()));
        Swapping::begin(EnglishTranslator::make(), $this->storage.'/vendor', $this->storage, 'r1');

        $status = Status::of($this->storage, $this->storage.'/vendor');
        $this->assertSame(Status::STOPPED_MID_SWAP, $status['code']);
        $this->assertStringContainsString('Do not run composer', implode(' ', $status['lines']));
    }
}
