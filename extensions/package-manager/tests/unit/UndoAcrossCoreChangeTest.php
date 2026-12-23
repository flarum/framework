<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Apply\Tree;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use PHPUnit\Framework\TestCase;

/**
 * Undo is never offered across a core version change.
 */
final class UndoAcrossCoreChangeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/em-undo-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/vendor/composer', 0775, true);
        mkdir($this->dir.'/runs', 0775, true);
        $this->core('2.0.2');
        mkdir($this->dir.'/runs/r1', 0775, true);
        touch($this->dir.'/runs/r1/composer.lock.before');
    }

    protected function tearDown(): void
    {
        Tree::delete($this->dir);
    }

    private function core(string $version, ?string $reference = null): void
    {
        file_put_contents($this->dir.'/vendor/composer/installed.php', '<?php return '.var_export(['versions' => ['flarum/core' => ['pretty_version' => $version, 'reference' => $reference]]], true).';');
        clearstatcache();
    }

    private function store(): RunStore
    {
        return new RunStore(EnglishTranslator::make(), $this->dir.'/runs', $this->dir.'/vendor');
    }

    public function test_a_finished_run_can_be_undone_while_flarum_is_unchanged(): void
    {
        $run = Run::start('r1', 1000)->finished(1001, 'done');
        $this->store()->save($run);

        $this->assertTrue($this->store()->undoable($run));
        $this->assertTrue($this->store()->present($run)['undoable']);
    }

    public function test_a_finished_run_is_not_undoable_once_flarum_has_changed(): void
    {
        $run = Run::start('r1', 1000)->finished(1001, 'done');
        $this->store()->save($run);
        $this->core('2.1.0-beta.3');

        $this->assertFalse($this->store()->undoable($run));
        $this->assertFalse($this->store()->present($run)['undoable']);
    }

    /** Two builds of 2.x-dev both say 2.x-dev: the commit tells them apart. */
    public function test_a_run_is_not_undoable_once_a_development_build_has_moved(): void
    {
        $this->core('2.x-dev', str_repeat('a', 40));
        $run = Run::start('r1', 1000)->finished(1001, 'done');
        $this->store()->save($run);
        $this->core('2.x-dev', str_repeat('b', 40));

        $this->assertFalse($this->store()->undoable($run));
    }

    /** Recorded before the commit was kept: the version alone still decides. */
    public function test_a_record_without_the_commit_still_counts(): void
    {
        $this->core('2.0.2', str_repeat('a', 40));
        $run = Run::start('r1', 1000)->finished(1001, 'done');
        file_put_contents($this->dir.'/runs/r1.json', json_encode($run->toArray()));
        file_put_contents($this->dir.'/runs/r1.json.core', '2.0.2');

        $this->assertTrue($this->store()->undoable($run));
    }

    public function test_a_run_with_no_record_is_not_undoable(): void
    {
        // An older run recorded no version.
        $run = Run::start('r1', 1000)->finished(1001, 'done');
        file_put_contents($this->dir.'/runs/r1.json', json_encode($run->toArray()));

        $this->assertFalse($this->store()->undoable($run));
    }

    public function test_a_failed_core_update_stays_undoable_after_its_files_moved(): void
    {
        // The failure is saved after the swap, so the record is the version it left.
        $this->core('2.1.0-beta.3');
        $run = Run::start('r1', 1000)->failed('boom', 'apply', 1001, 'failed');
        $this->store()->save($run);

        $this->assertTrue($this->store()->undoable($run));
    }

    public function test_a_store_without_a_vendor_path_keeps_the_old_rule(): void
    {
        $run = Run::start('r1', 1000)->finished(1001, 'done');
        $store = new RunStore(EnglishTranslator::make(), $this->dir.'/runs');
        $store->save($run);

        $this->assertTrue($store->undoable($run));
        $this->assertFalse($store->undoable(Run::start('r2', 1000)));
    }

    public function test_a_run_that_saved_nothing_to_go_back_to_is_not_undoable(): void
    {
        $run = Run::start('r1', 1000)->failed('boom', 'plan', 1001, 'failed');
        $this->store()->save($run);
        unlink($this->dir.'/runs/r1/composer.lock.before');

        $this->assertFalse($this->store()->undoable($run));
    }
}
